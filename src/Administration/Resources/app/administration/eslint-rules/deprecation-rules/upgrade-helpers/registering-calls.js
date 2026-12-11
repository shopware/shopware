/**
 * @sw-package framework
 *
 * Finds the call that registers a file lazily, as in `Component.extend('acme-list', 'sw-order-list', () =>
 * import('./acme-list'))` in a script of a folder above it. Such a file only holds `export default {...}`, and
 * its folder is often named after the new component rather than after the core component it extends.
 *
 * The scripts are read from the folder of the file upwards, up to the folder with the `main.js` or `main.ts` of
 * the extension and at most six folders above the file. The files are only read, never written.
 */

const fs = require('fs');
const path = require('path');

const SCRIPT = /\.(?:[cm]?js|[cm]?ts)$/;
const SPEC = /\.spec\.[cm]?[jt]s$/;
const ENTRY = /^main\.[jt]s$/;
const LEVELS_ABOVE = 6;
const LAZY_CALL =
    /Component\s*\.\s*(register|override|extend)\(\s*(['"`])([\w-]+)\2\s*,\s*(?:(['"`])([\w-]+)\4\s*,\s*)?(?:async\s*)?\(\s*\)\s*=>\s*import\(\s*(?:\/\*[\s\S]*?\*\/\s*)?(['"`])([^'"`]+)\6\s*\)/g;
const SOURCE_EXTENSION = /\.(?:[cm]?js|[cm]?ts|vue)$/;

const folders = new Map();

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

    return scriptNames(names).flatMap((name) => {
        const file = path.join(directory, name);
        const source = readSource(file);

        return source === null ? [] : [{ file, source }];
    });
}

function lazyCalls({ file, source }) {
    return [...source.matchAll(LAZY_CALL)].flatMap((match) => {
        const [, method, , name, , base, , specifier] = match;

        if (method === 'extend' && base === undefined) {
            return [];
        }

        return [
            {
                method,
                target: method === 'extend' ? base : name,
                imports: path.resolve(path.dirname(file), specifier).replace(SOURCE_EXTENSION, ''),
            },
        ];
    });
}

/**
 * The lazy registering calls of a folder, and whether it is the root of the extension. A folder is read again
 * once one of its scripts changed, so an editor that keeps ESLint running sees an edit.
 */
function folderCalls(directory) {
    let names;

    try {
        names = fs.readdirSync(directory);
    } catch {
        return { calls: [], isRoot: true };
    }

    const scripts = scriptNames(names);
    const stamp = scripts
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

    const entry = {
        calls: readScripts(directory).flatMap(lazyCalls),
        isRoot: names.some((name) => ENTRY.test(name)),
    };

    folders.set(directory, { stamp, entry });

    return entry;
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
 * The lazy `Component.register|override|extend` call that imports the file, as `{ method, target }`, or `null`.
 * `target` is the component an override or an extension builds on.
 */
function registeredAs(filename) {
    const names = importedAs(path.resolve(filename));
    let directory = path.dirname(path.resolve(filename));

    for (let level = 0; level <= LEVELS_ABOVE; level += 1) {
        const { calls, isRoot } = folderCalls(directory);
        const call = calls.find(({ imports }) => names.includes(imports));

        if (call) {
            return { method: call.method, target: call.target };
        }

        const parent = path.dirname(directory);

        if (isRoot || parent === directory) {
            return null;
        }

        directory = parent;
    }

    return null;
}

/**
 * Who the file belongs to by the call that registers it lazily: `{ targets: [<component>], ownComponent: false }`
 * for an override or an extension, `{ targets: [], ownComponent: true }` for a component of the extension, `null`
 * without such a call.
 */
function lazyOwner(filename) {
    const registration = registeredAs(filename);

    if (registration === null) {
        return null;
    }

    return registration.method === 'register'
        ? { targets: [], ownComponent: true }
        : { targets: [registration.target], ownComponent: false };
}

module.exports = {
    readScripts,
    lazyOwner,
};
