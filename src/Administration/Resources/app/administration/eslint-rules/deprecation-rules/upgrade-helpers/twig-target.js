/**
 * @sw-package framework
 *
 * Finds the component a Twig template belongs to. A template alone does not name its component, so the helper reads
 * the scripts next to it (`index.js`, but also `sw-order-list.js` and the like, specs excluded); the files are only
 * read, never written.
 *
 * - When a script next to the template or in a folder next to its own imports the template and passes it as
 *   `template` to registering calls, those calls decide: the
 *   targets are the components they override or extend, and a template that only `Component.register` gets belongs
 *   to a component the extension registers itself.
 * - Otherwise the targets are the core components of `Component.override('<name>'` and
 *   `Component.extend('<new>', '<name>'` in those scripts, otherwise of the call in a folder above that registers
 *   one of them lazily (see `registering-calls.js`), otherwise the file name (`sw-order-list.html.twig`) or the
 *   folder name when it is a core component name.
 * - The template belongs to a component the extension registers itself when those scripts register a component and
 *   override or extend none, or when a script above registers one of them lazily with `Component.register`, also
 *   when that only matches by the template's file or folder name, as in
 *   `Component.register('sw-cms-el-config-acme', () => import('./config'))`.
 */

const fs = require('fs');
const path = require('path');
const { isTwigFile } = require('./todo-comment');
const { CORE_COMPONENT_NAME, fileTargets } = require('./override-target');
const { componentCalls, lazyOwner, ownerOfCalls, readScripts } = require('./registering-calls');


function physicalFilename(context) {
    return context.physicalFilename ?? context.filename ?? '';
}

function escapeRegExp(text) {
    return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

function joinedSources(directory) {
    return readScripts(directory)
        .map(({ source }) => source)
        .join('\n');
}

const isRegister = ({ method }) => method === 'register';
const isOverride = (call) => !isRegister(call);

/**
 * The components that the `override('<name>'` and `extend('<new>', '<name>'` calls among `calls` name.
 */
function overrideTargets(calls) {
    const targets = calls
        .filter(isOverride)
        .map(({ target }) => target)
        .filter((target) => target !== null);

    return [...new Set(targets)];
}

function siblingFolders(folder) {
    try {
        return fs
            .readdirSync(path.dirname(folder), { withFileTypes: true })
            .filter((entry) => entry.isDirectory() && path.join(path.dirname(folder), entry.name) !== folder)
            .map((entry) => path.join(path.dirname(folder), entry.name));
    } catch {
        return [];
    }
}

/**
 * The scripts in the folder of the linted template or in a folder next to it that import it, as
 * `{ file, source, importedAs }`. `importedAs` is the name of the default import of the template, `null` for any
 * other import.
 */
function importingScripts(context) {
    const filename = physicalFilename(context);
    const folder = path.dirname(filename);

    return [folder, ...siblingFolders(folder)].flatMap((directory) => {
        const relative = path.relative(directory, filename).split(path.sep).join('/');
        const specifier = escapeRegExp(relative.startsWith('.') ? relative : `./${relative}`);
        const importsTemplate = new RegExp(`(['"\`])${specifier}\\1`);
        const importedAs = new RegExp(`import\\s+([\\w$]+)\\s+from\\s+(['"\`])${specifier}\\2`);

        return readScripts(directory)
            .filter(({ source }) => importsTemplate.test(source))
            .map((script) => ({ ...script, importedAs: importedAs.exec(script.source)?.[1] ?? null }));
    });
}

/**
 * The calls of a script that get the imported template as their own `template`. The options of a call end where
 * the next call starts.
 */
function callsWithTemplate({ source, importedAs }) {
    if (importedAs === null) {
        return [];
    }

    const calls = componentCalls(source).filter(({ target }) => target !== null);
    const value =
        importedAs === 'template' ? '(?:\\s*:\\s*template)?\\s*[,}]' : `\\s*:\\s*${escapeRegExp(importedAs)}(?![\\w$])`;
    const passesTemplate = new RegExp(`(?<=[{,]\\s*)template${value}`);

    return calls.filter((call, index) => passesTemplate.test(source.slice(call.index, calls[index + 1]?.index)));
}

/**
 * The owner of a template that the importing scripts pass to a registering call, or `null` when none does, as for
 * options that reach the call from another file.
 */
function ownerByCall(scripts) {
    return ownerOfCalls(scripts.flatMap(callsWithTemplate));
}

function templateNames(filename) {
    return [path.basename(filename).replace(/(\.html)?\.twig$/, ''), path.basename(path.dirname(filename))];
}

/**
 * The file name (`sw-order-list.html.twig`) and the folder name of a template, when they are core component names.
 */
function coreComponentNames(filename) {
    return [...new Set(templateNames(filename).filter((name) => CORE_COMPONENT_NAME.test(name)))];
}

function ownerByName(filename) {
    const names = templateNames(filename);
    const parentSources = joinedSources(path.dirname(path.dirname(filename)));

    return {
        targets: coreComponentNames(filename),
        ownComponent: componentCalls(parentSources).some((call) => isRegister(call) && names.includes(call.name)),
    };
}

/**
 * The owner by all scripts next to the template, for a template that no script there passes to a call.
 */
function ownerBySiblings(context) {
    const filename = physicalFilename(context);
    const scripts = readScripts(path.dirname(filename));
    const calls = componentCalls(scripts.map(({ source }) => source).join('\n'));

    if (calls.some(isOverride)) {
        const targets = overrideTargets(calls);

        return { targets: targets.length > 0 ? targets : coreComponentNames(filename), ownComponent: false };
    }

    const owner = scripts.map(({ file }) => lazyOwner(file)).find(Boolean);

    if (calls.some(isRegister) || owner?.ownComponent) {
        return { targets: coreComponentNames(filename), ownComponent: true };
    }

    return owner ?? ownerByName(filename);
}

/**
 * The core components one script that imports the template passes it to, by the calls of that script.
 */
function scriptTargets({ file, source }, names) {
    const calls = componentCalls(source);
    const targets = overrideTargets(calls);

    if (targets.length > 0) {
        return targets;
    }

    if (calls.some(isRegister)) {
        return [];
    }

    return lazyOwner(file)?.targets ?? names;
}

/**
 * The core components the importing scripts pass the template to, each by its own calls, or `null` without an
 * importing script.
 */
function targetsByImports(scripts, filename) {
    if (scripts.length === 0) {
        return null;
    }

    const names = coreComponentNames(filename);

    return [...new Set(scripts.flatMap((script) => scriptTargets(script, names)))];
}

/**
 * The core components the linted template may override, and whether it belongs to a component the extension
 * registers itself.
 */
function templateOwner(context) {
    return ownerByCall(importingScripts(context)) ?? ownerBySiblings(context);
}

/**
 * The core components the linted template overrides, for the script rewrite codemods: like `templateOwner()`, but
 * a script that imports the template decides by its own calls before the scripts next to it do. For an
 * `export default {…}` that is passed to an override elsewhere, that is the target of the call that registers the
 * script lazily, otherwise the core component name of the file or folder.
 */
function templateTargets(context) {
    const scripts = importingScripts(context);

    return (
        ownerByCall(scripts)?.targets ??
        targetsByImports(scripts, physicalFilename(context)) ??
        ownerBySiblings(context).targets
    );
}

/**
 * The core components the linted template may override.
 */
function twigTargets(context) {
    return templateOwner(context).targets;
}

/**
 * The core components whose template the linted file overrides: for `.html.twig` files from the scripts next to it,
 * for `.vue` files from their own script.
 */
function targetsOfTemplate(context) {
    return isTwigFile(context) ? twigTargets(context) : fileTargets(context);
}

module.exports = {
    physicalFilename,
    escapeRegExp,
    importingScripts,
    templateOwner,
    templateTargets,
    twigTargets,
    targetsOfTemplate,
};
