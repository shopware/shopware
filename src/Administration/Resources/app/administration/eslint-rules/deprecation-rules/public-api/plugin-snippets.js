/**
 * @sw-package framework
 *
 * The snippet keys an extension defines itself, in the `.json` files of its `snippet` or `snippets` folders below the
 * folder with its `main.js` or `main.ts`, the outermost one when a folder below has a `main` file of its own. Extensions often add keys to a namespace of the core, such as
 * `sw-customer.acme.title`, so such a key is no use of the core. The files are only read, never written.
 */

const fs = require('fs');
const path = require('path');

const ENTRY = /^main\.[jt]s$/;
const SNIPPET_FOLDER = /^snippets?$/;

const rootByFolder = new Map();
const filesByRoot = new Map();
const keysByFile = new Map();

function isEntryFolder(directory) {
    try {
        return fs.readdirSync(directory).some((name) => ENTRY.test(name));
    } catch {
        return false;
    }
}

/** The outermost folder with a `main.js` or `main.ts`, without climbing above the `administration` folder. */
function entryFolderOf(directory) {
    if (!rootByFolder.has(directory)) {
        const parent = path.dirname(directory);
        const above = path.basename(directory) === 'administration' || parent === directory ? null : entryFolderOf(parent);

        rootByFolder.set(directory, above ?? (isEntryFolder(directory) ? directory : null));
    }

    return rootByFolder.get(directory);
}

function filesBelow(directory) {
    let entries;

    try {
        entries = fs.readdirSync(directory, { withFileTypes: true });
    } catch {
        return [];
    }

    return entries.flatMap((entry) => {
        const file = path.join(directory, entry.name);

        if (entry.isDirectory()) {
            return entry.name === 'node_modules' ? [] : filesBelow(file);
        }

        return SNIPPET_FOLDER.test(path.basename(directory)) && entry.name.endsWith('.json') ? [file] : [];
    });
}

function snippetFilesBelow(root) {
    if (!filesByRoot.has(root)) {
        filesByRoot.set(root, filesBelow(root));
    }

    return filesByRoot.get(root);
}

/** Every key of a snippet file, with the keys that only group others, such as `sw-customer.acme`. */
function keysOf(value, prefix = '') {
    if (value === null || typeof value !== 'object') {
        return [];
    }

    return Object.entries(value).flatMap(([key, child]) => [`${prefix}${key}`, ...keysOf(child, `${prefix}${key}.`)]);
}

/** The keys of a file, read again once it changed. */
function keysOfFile(file) {
    let mtimeMs;

    try {
        mtimeMs = fs.statSync(file).mtimeMs;
    } catch {
        return new Set();
    }

    const known = keysByFile.get(file);

    if (known?.mtimeMs === mtimeMs) {
        return known.keys;
    }

    let keys;

    try {
        keys = new Set(keysOf(JSON.parse(fs.readFileSync(file, 'utf8'))));
    } catch {
        keys = new Set();
    }

    keysByFile.set(file, { mtimeMs, keys });

    return keys;
}

/**
 * Whether the extension of the linted file defines the snippet key itself.
 */
function definesSnippetKey(filename, key) {
    const root = entryFolderOf(path.dirname(path.resolve(filename)));

    return root !== null && snippetFilesBelow(root).some((file) => keysOfFile(file).has(key));
}

module.exports = {
    definesSnippetKey,
};
