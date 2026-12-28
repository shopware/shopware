/**
 * @sw-package framework
 *
 * Finds the default import of a name and resolves a relative import to the file Vite loads for it. The files are
 * only checked, never read.
 */

const fs = require('fs');
const path = require('path');

// The order in which Vite resolves an import without extension
const EXTENSIONS = [
    '.mjs',
    '.js',
    '.mts',
    '.ts',
    '.jsx',
    '.tsx',
    '.json',
];

function isFile(file) {
    try {
        return fs.statSync(file).isFile();
    } catch {
        return false;
    }
}

/** The file a relative import of `importer` resolves to, `null` for a package or a missing file. */
function resolveImport(importer, source) {
    if (!source.startsWith('./') && !source.startsWith('../')) {
        return null;
    }

    const base = path.resolve(path.dirname(importer), source);

    if (path.extname(base) && isFile(base)) {
        return base;
    }

    return EXTENSIONS.map((extension) => `${base}${extension}`).find(isFile) ?? null;
}

/** The import declaration that binds `localName` as its default import, or `null`. */
function defaultImportOf(ast, localName) {
    return (
        ast.body.find(
            (statement) =>
                statement.type === 'ImportDeclaration' &&
                statement.specifiers.some(
                    (specifier) => specifier.type === 'ImportDefaultSpecifier' && specifier.local.name === localName,
                ),
        ) ?? null
    );
}

module.exports = {
    resolveImport,
    defaultImportOf,
};
