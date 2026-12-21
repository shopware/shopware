/**
 * @sw-package framework
 *
 * Tells which code a spec of the Administration tests, and which Jest tests it registers, also with the feature flag
 * helpers of `test/_setup/jest-extensions.ts`.
 */

const path = require('path');

/** The functions a spec registers a test with. */
const TEST_FUNCTIONS = new Set([
    'it',
    'test',
]);

/** The modifiers of a test function that still register a plain test, like `it.only`. */
const PLAIN_MODIFIERS = new Set([
    'only',
    'skip',
    'failing',
    'concurrent',
]);

/** Every function a spec registers a test with, also the skipped and focused ones of the Jasmine style. */
const ANY_TEST_FUNCTION = new Set([
    'it',
    'test',
    'xit',
    'xtest',
    'fit',
]);

/** The functions that register a hook around the tests of a suite. */
const HOOK_FUNCTIONS = new Set([
    'beforeAll',
    'beforeEach',
    'afterAll',
    'afterEach',
]);

/** Statements that declare something, which registers no test on its own. */
const DECLARATIONS = new Set([
    'ImportDeclaration',
    'VariableDeclaration',
    'FunctionDeclaration',
    'ClassDeclaration',
    'TSTypeAliasDeclaration',
    'TSInterfaceDeclaration',
    'EmptyStatement',
]);

/** The flag helpers of a test function: `it.deprecated(flag)` and `it.activeFeatureFlags([flags])`. */
const FLAG_HELPERS = new Set([
    'deprecated',
    'activeFeatureFlags',
]);

/**
 * The directory of the code a spec tests, as a path like the deprecation index writes it: the spec's own directory,
 * or for a split spec in `<name>.spec/`, the directory that holds that folder.
 *
 * @example
 * specHomeDirectory('src/module/sw-order/page/sw-order-list/sw-order-list.spec/filters.spec.js');
 * // 'src/module/sw-order/page/sw-order-list'
 */
function specHomeDirectory(file) {
    const directories = file.split('/').slice(0, -1);
    const specFolder = directories.findIndex((directory) => directory.endsWith('.spec'));

    return (specFolder === -1 ? directories : directories.slice(0, specFolder)).join('/');
}

/**
 * The directory of a path like the deprecation index writes it, like `src/app/sw-example` for its `index.js`.
 */
function directoryOf(file) {
    return file.split('/').slice(0, -1).join('/');
}

/**
 * The name of the code a spec tests, as its file or its `<name>.spec/` folder gives it, like `sw-order-list` for
 * `sw-order-list.spec.js` and for `sw-order-list.spec/filters.spec.js`, or `sw-order-list.criteria` for
 * `sw-order-list.criteria.spec.ts`.
 */
function specStem(file) {
    const parts = file.split('/');
    const specFolder = parts.slice(0, -1).find((part) => part.endsWith('.spec'));

    return (specFolder ?? parts.at(-1)).replace(/\.spec(?:\.[jt]s)?$/, '');
}

/**
 * The file name of a unit's source without its extension, like `document.api.service` or `index`.
 */
function sourceName(unit) {
    return path.posix.basename(unit.source).replace(/\.[jt]s$/, '');
}

/**
 * The units of the deprecation index that a spec tests. Of the units whose source sits in its home directory, these
 * are the ones whose file the spec is named after, like `document.api.service.js` for
 * `document.api.service.spec.js`, and otherwise the ones whose source is an `index` file, like a component's.
 */
function subjectUnitsOf(index, file) {
    const home = specHomeDirectory(file);
    const stem = specStem(file);
    const units = [...new Set(Object.values(index.byFile).flat())].filter(
        (unit) => unit.source && directoryOf(unit.source) === home,
    );
    const named = units.filter((unit) => stem === sourceName(unit) || stem.startsWith(`${sourceName(unit)}.`));

    return named.length > 0 ? named : units.filter((unit) => sourceName(unit) === 'index');
}

/**
 * The text of a string literal or of a template literal without placeholders, `null` for any other node.
 */
function stringOf(node) {
    if (node?.type === 'Literal') {
        return typeof node.value === 'string' ? node.value : null;
    }

    return node?.type === 'TemplateLiteral' && node.expressions.length === 0 ? node.quasis[0].value.cooked : null;
}

/**
 * The callee that registers a test, with a table of `.each(rows)` taken off: `it` for `it.each(rows)`,
 * `it.deprecated('v6.8.0.0')` for `it.deprecated('v6.8.0.0').each(rows)`.
 */
function withoutEach(callee) {
    const isEach =
        callee.type === 'CallExpression' &&
        callee.callee.type === 'MemberExpression' &&
        !callee.callee.computed &&
        callee.callee.property.name === 'each';

    return isEach ? callee.callee.object : callee;
}

/**
 * Whether `node` is a test function with or without a modifier, like `it`, `test` or `it.only`.
 */
function isTestFunction(node) {
    if (node.type === 'Identifier') {
        return TEST_FUNCTIONS.has(node.name);
    }

    return (
        node.type === 'MemberExpression' &&
        !node.computed &&
        node.object.type === 'Identifier' &&
        TEST_FUNCTIONS.has(node.object.name) &&
        PLAIN_MODIFIERS.has(node.property.name)
    );
}

/**
 * The name of the flag helper that `node` calls, like `deprecated` for `it.deprecated('v6.8.0.0')`, `null` otherwise.
 */
function flagHelperOf(node) {
    const { callee } = node.type === 'CallExpression' ? node : {};
    const isHelper =
        callee?.type === 'MemberExpression' &&
        !callee.computed &&
        callee.object.type === 'Identifier' &&
        TEST_FUNCTIONS.has(callee.object.name) &&
        FLAG_HELPERS.has(callee.property.name);

    return isHelper ? callee.property.name : null;
}

/**
 * The flags a flag helper call names, like `['v6.8.0.0']` for `it.deprecated('v6.8.0.0')` and for
 * `it.activeFeatureFlags(['v6.8.0.0'])`. `null` stands for a flag that is no string literal.
 */
function helperFlags(helperCall) {
    const [argument] = helperCall.arguments;
    const flags = argument?.type === 'ArrayExpression' ? argument.elements : [argument];

    return flags.map(stringOf);
}

/**
 * `{ kind, flags, body }` of a call that registers a Jest test, also with `.each(rows)`: `kind` is `plain`, or the
 * flag helper, `deprecated` or `activeFeatureFlags`, `flags` the flags it names and `body` the test function.
 * `null` for any other call, and for a test without a function, which Jest only lists as planned.
 *
 * @example
 * jestTestOf(parse("it.deprecated('v6.8.0.0').each(rows)('works', () => {})"));
 * // { kind: 'deprecated', flags: ['v6.8.0.0'], body: <the arrow function> }
 */
function jestTestOf(call) {
    const body = call.arguments.find((argument) =>
        [
            'ArrowFunctionExpression',
            'FunctionExpression',
        ].includes(argument.type),
    );
    const registrar = withoutEach(call.callee);

    if (!body) {
        return null;
    }

    if (isTestFunction(registrar)) {
        return { kind: 'plain', flags: [], body };
    }

    const helper = flagHelperOf(registrar);

    return helper ? { kind: helper, flags: helperFlags(registrar), body } : null;
}

/**
 * Whether Jest runs a file as a spec, like `x.spec.js` or `x.spec/loading.spec.ts`, but not a helper in `x.spec/`.
 */
function isTestFile(file) {
    return /\.spec\.[jt]s$/.test(file);
}

/**
 * Whether a file is test code: a spec, or a helper in the folder of a split spec, like `x.spec/create-wrapper.ts`.
 */
function isSpecFile(file) {
    return isTestFile(file) || /\.spec[\\/]/.test(file);
}

/**
 * The name a chain of calls and members starts with, like `it` for `it.deprecated('v6.8.0.0').each(rows)`.
 */
function calleeRoot(node) {
    let current = node;

    while (current?.type === 'CallExpression' || current?.type === 'MemberExpression') {
        current = current.type === 'CallExpression' ? current.callee : current.object;
    }

    return current?.type === 'Identifier' ? current.name : null;
}

/**
 * Whether `node` holds a call that registers a Jest test in any form, like `it.skip('…')` or `test.each(rows)(…)`.
 */
function holdsTest(node, visitorKeys) {
    if (node.type === 'CallExpression' && ANY_TEST_FUNCTION.has(calleeRoot(node.callee))) {
        return true;
    }

    return (visitorKeys[node.type] ?? [])
        .flatMap((key) => node[key])
        .some((child) => typeof child?.type === 'string' && holdsTest(child, visitorKeys));
}

/**
 * The block a `describe()` statement builds its suite in, also of `describe.each(rows)(…)` and `describe.skip(…)`.
 * `null` for any other statement.
 */
function suiteBodyOf(statement) {
    const call = statement.type === 'ExpressionStatement' ? statement.expression : null;

    if (call?.type !== 'CallExpression' || calleeRoot(call.callee) !== 'describe') {
        return null;
    }

    const builder = call.arguments.find((argument) =>
        [
            'ArrowFunctionExpression',
            'FunctionExpression',
        ].includes(argument.type),
    );

    return builder?.body.type === 'BlockStatement' ? builder.body : null;
}

/**
 * Whether a statement of a spec or a suite can register no test: a declaration, a hook, a `jest.*()` call, or a
 * suite that is empty itself. Any other call might register tests through a helper.
 */
function isInert(statement, visitorKeys) {
    if (DECLARATIONS.has(statement.type)) {
        return true;
    }

    const suite = suiteBodyOf(statement);

    if (suite) {
        return isEmptySuite(suite.body, visitorKeys);
    }

    const call = statement.type === 'ExpressionStatement' ? statement.expression : null;
    const root = call?.type === 'CallExpression' ? calleeRoot(call.callee) : null;

    return HOOK_FUNCTIONS.has(root) || root === 'jest';
}

/**
 * Whether the statements of a spec or of a suite register no test, so the suite only runs its hooks for nothing.
 * Use it to find a `describe()` or a spec file that the removal of its tests left empty.
 */
function isEmptySuite(statements, visitorKeys) {
    return statements.every((statement) => isInert(statement, visitorKeys) && !holdsTest(statement, visitorKeys));
}

module.exports = {
    isTestFile,
    isSpecFile,
    suiteBodyOf,
    isEmptySuite,
    specHomeDirectory,
    directoryOf,
    subjectUnitsOf,
    stringOf,
    jestTestOf,
};
