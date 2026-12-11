/**
 * @sw-package framework
 *
 * Finds the component an `.html.twig` template belongs to. A template alone does not name its component, so the
 * helper reads the scripts next to it (`index.js`, but also `sw-order-list.js` and the like, specs excluded); the
 * files are only read, never written.
 *
 * - The targets are the core components of `Component.override('<name>'` and `Component.extend('<new>', '<name>'`
 *   in those scripts, otherwise the file name (`sw-order-list.html.twig`) or the folder name when it is a core
 *   component name.
 * - The template belongs to a component the extension registers itself when those scripts register a component and
 *   override or extend none, or when a script of the folder above registers it lazily under the template's file or
 *   folder name, as in `Component.register('sw-cms-el-config-acme', () => import('./config'))`.
 */

const fs = require('fs');
const path = require('path');
const { physicalFilename, isTwigFile } = require('./todo-comment');
const { CORE_COMPONENT_NAME, fileTargets } = require('./override-target');

const CALL = /Component\s*\.\s*(override|extend)\(\s*(['"`])([\w-]+)\2\s*(?:,\s*(['"`])([\w-]+)\4)?/g;
const REGISTER = /Component\s*\.\s*register\(\s*(['"`])([\w-]+)\1/g;
const REGISTER_CALL = /Component\s*\.\s*register\(/;
const SCRIPT = /\.(?:[cm]?js|[cm]?ts)$/;
const SPEC = /\.spec\.[cm]?[jt]s$/;
const targetsCache = new WeakMap();

/**
 * The scripts in a folder as `{ file, source }`, specs excluded, sorted by name.
 */
function readScripts(directory) {
    let names;

    try {
        names = fs.readdirSync(directory);
    } catch {
        return [];
    }

    return names
        .filter((name) => SCRIPT.test(name) && !SPEC.test(name))
        .sort()
        .flatMap((name) => {
            const file = path.join(directory, name);

            try {
                return [{ file, source: fs.readFileSync(file, 'utf8') }];
            } catch {
                return [];
            }
        });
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
    return templateNames(filename).filter((name) => CORE_COMPONENT_NAME.test(name));
}

/**
 * The core components the linted template may override, and whether it belongs to a component the extension
 * registers itself.
 */
function templateOwner(context) {
    const filename = physicalFilename(context);
    const directory = path.dirname(filename);
    const siblings = joinedSources(directory);
    const names = templateNames(filename);
    const targets = new Set(overrideTargets(siblings));

    if (targets.size === 0) {
        coreComponentNames(filename).forEach((name) => targets.add(name));
    }

    const ownComponent =
        !/Component\s*\.\s*(override|extend)\(/.test(siblings) &&
        (registersComponent(siblings) ||
            [...joinedSources(path.dirname(directory)).matchAll(REGISTER)].some((match) => names.includes(match[2])));

    return { targets: [...targets], ownComponent };
}

/**
 * The core components the linted template may override.
 */
function twigTargets(context) {
    return templateOwner(context).targets;
}

/**
 * The core components whose template the linted file overrides: for `.html.twig` files from the scripts next to it,
 * for `.vue` files from their own script. Read once per parsed file, because it reads the folder.
 */
function targetsOfTemplate(context) {
    const ast = context.sourceCode.ast;

    if (!targetsCache.has(ast)) {
        targetsCache.set(ast, isTwigFile(context) ? twigTargets(context) : fileTargets(context));
    }

    return targetsCache.get(ast);
}

module.exports = {
    readScripts,
    overrideTargets,
    registersComponent,
    coreComponentNames,
    templateOwner,
    twigTargets,
    targetsOfTemplate,
};
