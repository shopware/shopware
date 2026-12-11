/**
 * @sw-package framework
 *
 * Reads the `Component.register|override|extend` calls of a script as text, and finds the calls that register a file
 * lazily, as in `Component.extend('acme-list', 'sw-order-list', () => import('./acme-list'))` in a script of a
 * folder above it. Such a file only holds `export default {...}`, and its folder is often named after the new
 * component rather than after the core component it extends.
 *
 * A call may stand behind a name the script destructures from `Component` (`const { extend } = Shopware.Component`)
 * and have comments between its arguments. A lazy registration passes `() => import('…')` or `import('…')`.
 *
 * The scripts are read from the folder of the file upwards, up to the folder with the `main.js` or `main.ts` of
 * the extension and at most six folders above the file. The files are only read, never written.
 */

const fs = require('fs');
const path = require('path');
const { escapeRegExp } = require('../utils/escape-reg-exp');

const SCRIPT = /\.(?:[cm]?js|[cm]?ts)$/;
const SPEC = /\.spec\.[cm]?[jt]s$/;
const ENTRY = /^main\.[jt]s$/;
const LEVELS_ABOVE = 6;
const METHODS = ['register', 'override', 'extend'];
// Each comment matches in one way only, otherwise a failing call backtracks through every split of a run of comments.
const SPACE = String.raw`(?:\s|//[^\n]*(?![^\n])|/\*(?:[^*]|\*(?!/))*\*/)*`;
const DESTRUCTURING = /(?:const|let|var)\s*\{([^}]*)\}\s*=\s*(?:Shopware\s*\.\s*)?Component\b(?!\s*\.)/g;
const SOURCE_EXTENSION = /\.(?:[cm]?js|[cm]?ts|vue)$/;

function quoted(group, characters = String.raw`[\w-]`) {
    return `(?<${group}Quote>['"\`])(?<${group}>${characters}+)\\k<${group}Quote>`;
}

const FACTORY_CALLEE = `Component${SPACE}\\.${SPACE}(?<method>${METHODS.join('|')})`;
const NAMES = `(?:${quoted('name')}${SPACE}(?:,${SPACE}${quoted('base')}${SPACE})?)?`;
const LAZY_IMPORT = `(?:,${SPACE}(?:async${SPACE})?(?:\\(${SPACE}\\)${SPACE}=>${SPACE})?import${SPACE}\\(${SPACE}${quoted('specifier', String.raw`[^'"\`]`)})?`;

const folders = new Map();

/**
 * The methods a script destructures from `Component`, by their local names.
 */
function destructuredMethods(source) {
    const methods = new Map();

    for (const [, list] of source.matchAll(DESTRUCTURING)) {
        list.split(',')
            .map((entry) => entry.split(':').map((part) => part.trim()))
            .filter(([method, local = method]) => METHODS.includes(method) && /^[\w$]+$/.test(local))
            .forEach(([method, local = method]) => methods.set(local, method));
    }

    return methods;
}

/**
 * A call through `Component.<method>` or through one of the destructured `locals`, with the names it passes and
 * what it imports lazily.
 */
function callPattern(locals) {
    const destructured = locals.map(escapeRegExp).join('|');
    const callee = destructured ? `${FACTORY_CALLEE}|(?<![\\w$.])(?<local>${destructured})` : FACTORY_CALLEE;

    return new RegExp(`(?:${callee})${SPACE}\\(${SPACE}${NAMES}${LAZY_IMPORT}`, 'g');
}

/**
 * The `register`, `override` and `extend` calls of a script, as `{ method, name, target, specifier, index }`.
 * `target` is the component an override or an extension builds on, that of a register the new component, `null`
 * when the script does not name it. `specifier` is what a lazy registration imports, otherwise `null`.
 */
function componentCalls(source) {
    const methods = destructuredMethods(source);

    return [...source.matchAll(callPattern([...methods.keys()]))].map(({ groups, index }) => {
        const method = groups.method ?? methods.get(groups.local);

        return {
            method,
            name: groups.name ?? null,
            target: (method === 'extend' ? groups.base : groups.name) ?? null,
            specifier: groups.specifier ?? null,
            index,
        };
    });
}

const isRegister = ({ method }) => method === 'register';
const isOverride = (call) => !isRegister(call);

/**
 * The components that the override and extend calls among `calls` name.
 */
function overrideTargets(calls) {
    const targets = calls
        .filter(isOverride)
        .map(({ target }) => target)
        .filter((target) => target !== null);

    return [...new Set(targets)];
}

function scriptNames(names) {
    return names.filter((name) => SCRIPT.test(name) && !SPEC.test(name)).sort();
}

function readSource(file) {
    try {
        return fs.readFileSync(file, 'utf8');
    } catch {
        return null;
    }
}

function lazyCalls({ file, source }) {
    return componentCalls(source)
        .filter(({ target, specifier }) => target !== null && specifier !== null)
        .map(({ method, target, specifier }) => ({
            method,
            target,
            imports: path.resolve(path.dirname(file), specifier).replace(SOURCE_EXTENSION, ''),
        }));
}

/**
 * The scripts of a folder as `{ file, source }`, specs excluded and sorted by name, their lazy registering calls,
 * and whether it is the root of the extension. A folder is read again once one of its scripts changed, so an
 * editor that keeps ESLint running sees an edit.
 */
function folderEntry(directory) {
    let names;

    try {
        names = fs.readdirSync(directory);
    } catch {
        return { scripts: [], calls: [], isRoot: true };
    }

    const stamp = scriptNames(names)
        .map((name) => {
            try {
                return `${name}:${fs.statSync(path.join(directory, name)).mtimeMs}`;
            } catch {
                return name;
            }
        })
        .join('\n');
    const known = folders.get(directory);

    if (known?.stamp === stamp) {
        return known.entry;
    }

    const scripts = scriptNames(names).flatMap((name) => {
        const file = path.join(directory, name);
        const source = readSource(file);

        return source === null ? [] : [{ file, source }];
    });
    const entry = { scripts, calls: scripts.flatMap(lazyCalls), isRoot: names.some((name) => ENTRY.test(name)) };

    folders.set(directory, { stamp, entry });

    return entry;
}

/**
 * The scripts in a folder as `{ file, source }`, specs excluded, sorted by name.
 */
function readScripts(directory) {
    return folderEntry(directory).scripts;
}

/**
 * What an import must name to load the file: the file without its extension, and for an `index` file its folder.
 */
function importedAs(filename) {
    const withoutExtension = filename.replace(SOURCE_EXTENSION, '');

    return path.basename(withoutExtension) === 'index'
        ? [withoutExtension, path.dirname(withoutExtension)]
        : [withoutExtension];
}

/**
 * The lazy `Component.register|override|extend` calls of the nearest folder that import the file, as
 * `{ method, target }`. `target` is the component an override or an extension builds on.
 */
function registeredAs(filename) {
    const names = importedAs(path.resolve(filename));
    let directory = path.dirname(path.resolve(filename));

    for (let level = 0; level <= LEVELS_ABOVE; level += 1) {
        const { calls, isRoot } = folderEntry(directory);
        const registrations = calls.filter(({ imports }) => names.includes(imports));
        const parent = path.dirname(directory);

        if (registrations.length > 0 || isRoot || parent === directory) {
            return registrations;
        }

        directory = parent;
    }

    return [];
}

/**
 * Who a file or template belongs to by the calls that register it: `{ targets: [<component>, …],
 * ownComponent: false }` for overrides or extensions, `{ targets: [], ownComponent: true }` for a component of the
 * extension, `null` without such a call.
 */
function ownerOfCalls(calls) {
    if (calls.length === 0) {
        return null;
    }

    const targets = overrideTargets(calls);

    return { targets, ownComponent: targets.length === 0 };
}

/**
 * Who the file belongs to by the calls that register it lazily, see `ownerOfCalls`.
 */
function lazyOwner(filename) {
    return ownerOfCalls(registeredAs(filename));
}

module.exports = {
    readScripts,
    componentCalls,
    isRegister,
    isOverride,
    overrideTargets,
    ownerOfCalls,
    lazyOwner,
};
