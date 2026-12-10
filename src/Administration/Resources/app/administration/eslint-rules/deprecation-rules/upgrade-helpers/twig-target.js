/**
 * @sw-package framework
 *
 * Finds the component an `.html.twig` template belongs to. A template alone does not name its component, so the
 * helper reads the scripts next to it (`index.js`, but also `sw-order-list.js` and the like, specs excluded); the
 * files are only read, never written.
 *
 * - When a script imports the template and passes it as `template` to registering calls, those calls decide: the
 *   targets are the components they override or extend, and a template that only `Component.register` gets belongs
 *   to a component the extension registers itself.
 * - Otherwise the targets are the core components of `Component.override('<name>'` and
 *   `Component.extend('<new>', '<name>'` in those scripts, otherwise of the call in a folder above that registers one of them lazily (see
 *   `registering-calls.js`), otherwise the file name (`sw-order-list.html.twig`) or the folder name when it is a
 *   core component name.
 * - The template belongs to a component the extension registers itself when those scripts register a component and
 *   override or extend none, or when a script above registers one of them lazily with `Component.register`, also
 *   when that only matches by the template's file or folder name, as in
 *   `Component.register('sw-cms-el-config-acme', () => import('./config'))`.
 */

const path = require('path');
const { isTwigFile } = require('./todo-comment');
const { fileTargets } = require('./override-target');
const { lazyOwner, readScripts } = require('./registering-calls');

const CORE_COMPONENT_NAME = /^sw-[a-z0-9-]+$/;
const CALL = /Component\s*\.\s*(override|extend)\(\s*(['"`])([\w-]+)\2\s*(?:,\s*(['"`])([\w-]+)\4)?/g;
const REGISTER = /Component\s*\.\s*register\(\s*(['"`])([\w-]+)\1/g;
const REGISTER_CALL = /Component\s*\.\s*register\(/;
const REGISTERING_CALL = /Component\s*\.\s*(override|extend|register)\(\s*(['"`])([\w-]+)\2\s*(?:,\s*(['"`])([\w-]+)\4)?/g;

function physicalFilename(context) {
    return context.physicalFilename ?? context.filename ?? '';
}

function escapeRegExp(text) {
    return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

/**
 * The scripts in the folder of the linted template that import it.
 */
function importingScripts(context) {
    const filename = physicalFilename(context);
    const importsTemplate = new RegExp(`(['"\`])\\./${escapeRegExp(path.basename(filename))}\\1`);

    return readScripts(path.dirname(filename)).filter(({ source }) => importsTemplate.test(source));
}

/**
 * The calls in `source` that get the template imported as `name` as their own `template`, as `{ method, target }`.
 * The options of a call end where the next call starts.
 */
function callsWithTemplate(source, name) {
    const calls = [...source.matchAll(REGISTERING_CALL)];
    const value = name === 'template' ? `(?:\\s*:\\s*template)?\\s*[,}]` : `\\s*:\\s*${escapeRegExp(name)}(?![\\w$])`;
    const passesTemplate = new RegExp(`(?<=[{,]\\s*)template${value}`);

    return calls
        .filter((call, index) => passesTemplate.test(source.slice(call.index, calls[index + 1]?.index)))
        .map(([, method, , own, , base]) => ({ method, target: method === 'extend' && base ? base : own }));
}

/**
 * The owner of a template that the scripts importing it pass to a registering call, or `null` when none does, as
 * for options that reach the call from another file.
 */
function ownerByCall(context) {
    const importedAs = new RegExp(
        `import\\s+([\\w$]+)\\s+from\\s+(['"\`])\\./${escapeRegExp(path.basename(physicalFilename(context)))}\\2`,
    );
    const calls = importingScripts(context).flatMap(({ source }) => {
        const [, name] = importedAs.exec(source) ?? [];

        return name === undefined ? [] : callsWithTemplate(source, name);
    });

    if (calls.length === 0) {
        return null;
    }

    const targets = calls.filter(({ method }) => method !== 'register').map(({ target }) => target);

    return { targets: [...new Set(targets)], ownComponent: targets.length === 0 };
}

function joinedSources(directory) {
    return readScripts(directory)
        .map(({ source }) => source)
        .join('\n');
}

/**
 * The components the `Component.override('<name>'` and `Component.extend('<new>', '<name>'` calls in `source` target.
 */
function overrideTargets(source) {
    return [...source.matchAll(CALL)].map((match) => (match[1] === 'extend' && match[5] ? match[5] : match[3]));
}

function registersComponent(source) {
    return REGISTER_CALL.test(source);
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
        ownComponent: [...parentSources.matchAll(REGISTER)].some((match) => names.includes(match[2])),
    };
}

/**
 * The core components the linted template may override, and whether it belongs to a component the extension
 * registers itself.
 */
function templateOwner(context) {
    const passed = ownerByCall(context);

    if (passed !== null) {
        return passed;
    }

    const filename = physicalFilename(context);
    const scripts = readScripts(path.dirname(filename));
    const siblings = scripts.map(({ source }) => source).join('\n');

    const calls = overrideTargets(siblings);

    if (/Component\s*\.\s*(override|extend)\(/.test(siblings)) {
        return { targets: calls.length > 0 ? [...new Set(calls)] : coreComponentNames(filename), ownComponent: false };
    }

    const owner = scripts.map(({ file }) => lazyOwner(file)).find(Boolean);

    if (registersComponent(siblings) || owner?.ownComponent) {
        return { targets: coreComponentNames(filename), ownComponent: true };
    }

    return owner ?? ownerByName(filename);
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
    readScripts,
    importingScripts,
    ownerByCall,
    overrideTargets,
    registersComponent,
    coreComponentNames,
    templateOwner,
    twigTargets,
    targetsOfTemplate,
};
