/**
 * @sw-package framework
 *
 * Reads and parses the scripts of an extension that are not linted themselves, and looks through TypeScript casts in
 * their AST. The files are only read, never written.
 */

const fs = require('fs');
const { parse } = require('@typescript-eslint/parser');

const SCRIPT = /\.(?:[cm]?js|[cm]?ts)$/;
const SPEC = /\.spec\.[cm]?[jt]s$/;
const TYPE_CAST = ['TSAsExpression', 'TSSatisfiesExpression', 'TSTypeAssertion'];

/** Whether a file name is a script, specs excluded. */
function isScript(name) {
    return SCRIPT.test(name) && !SPEC.test(name);
}

/** The source of a file, or `null` when it cannot be read. */
function readSource(file) {
    try {
        return fs.readFileSync(file, 'utf8');
    } catch {
        return null;
    }
}

/** The AST of a script, or `null` when it cannot be parsed. */
function parseScript({ file, source }) {
    try {
        return parse(source, { ecmaVersion: 'latest', sourceType: 'module', range: true, loc: true, filePath: file });
    } catch {
        return null;
    }
}

/** The expression inside `x as T`, `x satisfies T` and `<T>x`, also nested. */
function withoutTypeCast(node) {
    return TYPE_CAST.includes(node?.type) ? withoutTypeCast(node.expression) : node;
}

module.exports = {
    isScript,
    readSource,
    parseScript,
    withoutTypeCast,
};
