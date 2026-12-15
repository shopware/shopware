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
 *   `Component.extend('<new>', '<name>'` in those scripts, otherwise of the call in a folder above that registers
 *   one of them lazily (see `registering-calls.js`), otherwise the file name (`sw-order-list.html.twig`) or the
 *   folder name when it is a core component name.
 * - The template belongs to a component the extension registers itself when those scripts register a component and
 *   override or extend none, or when a script above registers one of them lazily with `Component.register`, also
 *   when that only matches by the template's file or folder name, as in
 *   `Component.register('sw-cms-el-config-acme', () => import('./config'))`.
 */

const path = require('path');
const { isTwigFile } = require('./todo-comment');
const { escapeRegExp } = require('../utils/escape-reg-exp');
const { fileTargets, findOverrides, overridesInScript } = require('./override-target');
const { lazyOwner, readScripts } = require('./registering-calls');

const CORE_COMPONENT_NAME = /^sw-[a-z0-9-]+$/;
const REGISTERING_CALL = /Component\s*\.\s*(override|extend|register)\(\s*(['"`])([\w-]+)\2\s*(?:,\s*(['"`])([\w-]+)\4)?/g;
const REGISTER = /Component\s*\.\s*register\(\s*(['"`])([\w-]+)\1/g;
const REGISTER_CALL = /Component\s*\.\s*register\(/;
const OVERRIDE_CALL = /Component\s*\.\s*(override|extend)\(/;

function physicalFilename(context) {
    return context.physicalFilename ?? context.filename ?? '';
}

function joinedSources(directory) {
    return readScripts(directory)
        .map(({ source }) => source)
        .join('\n');
}

/**
 * The calls in `source` that name their component, as `{ method, target, index }`. The target of an extend is the
 * component it builds on, that of a register the new component.
 */
function registeringCalls(source) {
    return [...source.matchAll(REGISTERING_CALL)].map(({ 1: method, 3: name, 5: base, index }) => ({
        method,
        target: method === 'extend' && base ? base : name,
        index,
    }));
}

/**
 * The components the `Component.override('<name>'` and `Component.extend('<new>', '<name>'` calls in `source` target.
 */
function overrideTargets(source) {
    return registeringCalls(source)
        .filter(({ method }) => method !== 'register')
        .map(({ target }) => target);
}

function registersComponent(source) {
    return REGISTER_CALL.test(source);
}

/**
 * The scripts in the folder of the linted template that import it, as `{ file, source, importedAs }`. `importedAs`
 * is the name of the default import of the template, `null` for any other import.
 */
function importingScripts(context) {
    const filename = physicalFilename(context);
    const basename = escapeRegExp(path.basename(filename));
    const importsTemplate = new RegExp(`(['"\`])\\./${basename}\\1`);
    const importedAs = new RegExp(`import\\s+([\\w$]+)\\s+from\\s+(['"\`])\\./${basename}\\2`);

    return readScripts(path.dirname(filename))
        .filter(({ source }) => importsTemplate.test(source))
        .map((script) => ({ ...script, importedAs: importedAs.exec(script.source)?.[1] ?? null }));
}

/**
 * The calls of a script that get the imported template as their own `template`. The options of a call end where
 * the next call starts.
 */
function callsWithTemplate({ source, importedAs }) {
    if (importedAs === null) {
        return [];
    }

    const calls = registeringCalls(source);
    const value =
        importedAs === 'template' ? '(?:\\s*:\\s*template)?\\s*[,}]' : `\\s*:\\s*${escapeRegExp(importedAs)}(?![\\w$])`;
    const templatePattern = new RegExp(`(?<=[{,]\\s*)template${value}`);

    return calls.filter((call, index) => templatePattern.test(source.slice(call.index, calls[index + 1]?.index)));
}

/**
 * The owner of a template that the importing scripts pass to a registering call, or `null` when none does, as for
 * options that reach the call from another file.
 */
function ownerByCall(scripts) {
    const calls = scripts.flatMap(callsWithTemplate);

    if (calls.length === 0) {
        return null;
    }

    const targets = calls.filter(({ method }) => method !== 'register').map(({ target }) => target);

    return { targets: [...new Set(targets)], ownComponent: targets.length === 0 };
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
 * The owner by all scripts next to the template, for a template that no script there passes to a call.
 */
function ownerBySiblings(context) {
    const filename = physicalFilename(context);
    const scripts = readScripts(path.dirname(filename));
    const siblings = scripts.map(({ source }) => source).join('\n');

    if (OVERRIDE_CALL.test(siblings)) {
        const calls = overrideTargets(siblings);

        return { targets: calls.length > 0 ? [...new Set(calls)] : coreComponentNames(filename), ownComponent: false };
    }

    const owner = scripts.map(({ file }) => lazyOwner(file)).find(Boolean);

    if (registersComponent(siblings) || owner?.ownComponent) {
        return { targets: coreComponentNames(filename), ownComponent: true };
    }

    return owner ?? ownerByName(filename);
}

/**
 * The core components one script that imports the template passes it to, by the calls of that script.
 */
function scriptTargets({ file, source }, names) {
    const calls = overrideTargets(source);

    if (calls.length > 0) {
        return calls;
    }

    if (registersComponent(source)) {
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
 * Whether the options of a call pass the template that the script imports as `importedAs`.
 */
function passesTemplate(options, importedAs) {
    return (options?.properties ?? []).some(
        (property) =>
            property.type === 'Property' &&
            !property.computed &&
            property.key.type === 'Identifier' &&
            property.key.name === 'template' &&
            property.value.type === 'Identifier' &&
            property.value.name === importedAs,
    );
}

/**
 * The owner of the linted `.html.twig` file, with `overrides()` that reads the overrides the template belongs to
 * from the scripts and calls that decided the targets, and only those that target one of the targets: the calls the
 * template is passed to, otherwise the overrides of the scripts next to it.
 */
function twigOwner(context) {
    const scripts = importingScripts(context);
    const byCall = ownerByCall(scripts);

    if (byCall) {
        return {
            ...byCall,
            overrides: () =>
                scripts.flatMap((script) =>
                    overridesInScript(script).filter(
                        ({ target, options }) =>
                            byCall.targets.includes(target) && passesTemplate(options, script.importedAs),
                    ),
                ),
        };
    }

    const owner = ownerBySiblings(context);

    return {
        ...owner,
        overrides: () =>
            readScripts(path.dirname(physicalFilename(context)))
                .flatMap(overridesInScript)
                .filter(({ target }) => owner.targets.includes(target)),
    };
}

/**
 * The core components the linted template may override, and whether it belongs to a component the extension
 * registers itself.
 */
function templateOwner(context) {
    const { targets, ownComponent } = twigOwner(context);

    return { targets, ownComponent };
}

/**
 * Like `templateOwner()`, for `.vue` and `.html.twig` files, with `overrides()` that reads the overrides the
 * template belongs to as `{ target, options }`: for a `.vue` file its own overrides.
 */
function templateOverride(context) {
    return isTwigFile(context)
        ? twigOwner(context)
        : { targets: fileTargets(context), ownComponent: false, overrides: () => findOverrides(context) };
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
    importingScripts,
    templateOwner,
    templateOverride,
    templateTargets,
    twigTargets,
    targetsOfTemplate,
};
