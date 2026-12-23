/**
 * @sw-package framework
 *
 * The snippet keys an extension defines itself, in the files `SnippetFinder.php` loads for it: `administration.json` and
 * `<locale>.json` anywhere below the folder with its `main.js` or `main.ts`, the outermost one when a folder below has a
 * `main` file of its own. Also the `.json` files that the scripts below that folder register with
 * `Shopware.Locale.extend('<locale>', <default import>)`, even when the file is outside that folder. Extensions often
 * add keys to a namespace of the core, such as `sw-customer.acme.title`, so such a key is no use of the core. The files
 * are only read, never written.
 */

const fs = require('fs');
const path = require('path');
const { cachedFileReader, cachedJsonReader } = require('./json-file');
const { walk } = require('../upgrade-helpers/component-tags');
const { shopwareAliases, memberPath } = require('../upgrade-helpers/global-calls');
const { resolveImport, defaultImportOf } = require('../upgrade-helpers/resolve-import');
const { isScript, parseScript, withoutTypeCast } = require('../upgrade-helpers/scripts');

const ENTRY = /^main\.[jt]s$/;
// `SnippetPatterns::ADMIN_SNIPPET_FILE_PATTERN`
const SNIPPET_FILE = /^(?:administration|[a-z]{2}(?:[_-][A-Z][a-z]{3})?(?:[_-](?:[A-Z]{2}|\d{3}))?)\.json$/;
// Only scripts that name `Locale` can register snippets, so the others are not parsed.
const NAMES_LOCALE = /\bLocale\b/;

const rootByFolder = new Map();
const filesByRoot = new Map();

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

        return [file];
    });
}

/** The files below a root that may hold snippets: the ones the server loads, and the scripts that may register some. */
function listingOf(root) {
    if (!filesByRoot.has(root)) {
        const files = filesBelow(root);

        filesByRoot.set(root, {
            loaded: files.filter((file) => SNIPPET_FILE.test(path.basename(file))),
            scripts: files.filter((file) => isScript(path.basename(file))),
        });
    }

    return filesByRoot.get(root);
}

/** The `.json` files a script passes to `Shopware.Locale.extend()`, also through `const { Locale } = Shopware`. */
function registeredSnippetFiles(source, file) {
    const ast = NAMES_LOCALE.test(source) ? parseScript({ file, source }) : null;

    if (ast === null) {
        return [];
    }

    const aliases = shopwareAliases(ast);
    const files = [];

    walk(ast, (node) => {
        const snippets = node.type === 'CallExpression' ? withoutTypeCast(node.arguments[1]) : null;

        if (snippets?.type !== 'Identifier' || memberPath(node.callee, aliases) !== 'Shopware.Locale.extend') {
            return;
        }

        const declaration = defaultImportOf(ast, snippets.name);
        const resolved = declaration ? resolveImport(file, declaration.source.value) : null;

        if (resolved?.endsWith('.json')) {
            files.push(resolved);
        }
    });

    return files;
}

const registeredSnippetFilesOf = cachedFileReader(registeredSnippetFiles);

function snippetFilesBelow(root) {
    const { loaded, scripts } = listingOf(root);

    return [...new Set([...loaded, ...scripts.flatMap((script) => registeredSnippetFilesOf(script) ?? [])])];
}

/** Every key of a snippet file, with the keys that only group others, such as `sw-customer.acme`. */
function keysOf(value, prefix = '') {
    if (value === null || typeof value !== 'object') {
        return [];
    }

    return Object.entries(value).flatMap(([key, child]) => [`${prefix}${key}`, ...keysOf(child, `${prefix}${key}.`)]);
}

const keysOfFile = cachedJsonReader((json) => new Set(keysOf(json)));

/**
 * Whether the extension of the linted file defines the snippet key itself.
 */
function definesSnippetKey(filename, key) {
    const root = entryFolderOf(path.dirname(path.resolve(filename)));

    return root !== null && snippetFilesBelow(root).some((file) => keysOfFile(file)?.has(key));
}

module.exports = {
    definesSnippetKey,
};
