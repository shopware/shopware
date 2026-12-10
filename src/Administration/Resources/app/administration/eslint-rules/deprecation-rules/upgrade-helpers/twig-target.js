/**
 * @sw-package framework
 *
 * Finds the component an `.html.twig` template belongs to. A template alone does not name its component, so the
 * helper reads the scripts next to it (`index.js`, but also `sw-order-list.js` and the like, specs excluded); the
 * files are only read, never written.
 *
 * - The targets are the core components of `Component.override('<name>'` and `Component.extend('<new>', '<name>'`
 *   in those scripts, otherwise of the call in a folder above that registers one of them lazily (see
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
const { readScripts, registeredAs } = require('./registering-calls');

const CORE_COMPONENT_NAME = /^sw-[a-z0-9-]+$/;
const CALL = /Component\s*\.\s*(override|extend)\(\s*(['"`])([\w-]+)\2\s*(?:,\s*(['"`])([\w-]+)\4)?/g;
const REGISTER = /Component\s*\.\s*register\(\s*(['"`])([\w-]+)\1/g;
const REGISTER_CALL = /Component\s*\.\s*register\(/;

function physicalFilename(context) {
    return context.physicalFilename ?? context.filename ?? '';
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
    const filename = physicalFilename(context);
    const scripts = readScripts(path.dirname(filename));
    const siblings = scripts.map(({ source }) => source).join('\n');

    const calls = overrideTargets(siblings);

    if (/Component\s*\.\s*(override|extend)\(/.test(siblings)) {
        return { targets: calls.length > 0 ? [...new Set(calls)] : coreComponentNames(filename), ownComponent: false };
    }

    const registration = scripts.map(({ file }) => registeredAs(file)).find(Boolean);

    if (registersComponent(siblings) || registration?.method === 'register') {
        return { targets: coreComponentNames(filename), ownComponent: true };
    }

    return registration ? { targets: [registration.target], ownComponent: false } : ownerByName(filename);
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
    readScripts,
    overrideTargets,
    registersComponent,
    coreComponentNames,
    templateOwner,
    twigTargets,
    targetsOfTemplate,
};
