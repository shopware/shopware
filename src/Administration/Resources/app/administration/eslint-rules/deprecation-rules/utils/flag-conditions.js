/**
 * @sw-package framework
 *
 * Reads the feature checks of the Administration, like `Shopware.Feature.isActive('V6_8_0_0')` in scripts and
 * `feature.isActive('v6.8.0.0')` in templates, and decides what a condition that checks a major flag is once that
 * major is active. Every operand other than the major flag is unknown, so a condition is decided only when the flag
 * decides it on its own. Then, at the major, one side of the branch stays and the other goes without rewriting logic.
 *
 * `scripts/generate-public-api/read/flag-conditions.ts` decides the same on the TypeScript AST, and the spec checks
 * that both agree. Unlike the generator, this module also follows the side of a ternary that a decided test picks.
 */

const espree = require('espree');

/** A major flag once written in upper snake case, like `V6_8_0_0` for `v6.8.0.0`. */
const MAJOR_FLAG = /^V(\d+)_(\d+)_0_0$/;

/** The object a feature check is called on: `Feature`, `Shopware.Feature`, `this.feature`, `this.$feature`. */
const FEATURE_OBJECT = /^\$?feature$/i;

/** Nodes that only wrap an expression for optional chaining or TypeScript, without changing its value. */
const WRAPPERS = new Set([
    'ChainExpression',
    'TSAsExpression',
    'TSNonNullExpression',
    'TSSatisfiesExpression',
]);

/**
 * The expression `node` wraps for optional chaining or TypeScript, or `node` itself.
 */
function unwrap(node) {
    let current = node;

    while (WRAPPERS.has(current?.type)) {
        current = current.expression;
    }

    return current;
}

/**
 * Whether `node` is the feature object a check is called on, also when reached through `Shopware` or `this`.
 */
function isFeatureObject(node) {
    const object = unwrap(node);

    if (object?.type === 'Identifier') {
        return FEATURE_OBJECT.test(object.name);
    }

    return object?.type === 'MemberExpression' && !object.computed && FEATURE_OBJECT.test(object.property.name);
}

/**
 * The text of a string literal or of a template literal without placeholders, `null` for any other node.
 */
function stringValue(node) {
    if (node?.type === 'Literal') {
        return typeof node.value === 'string' ? node.value : null;
    }

    return node?.type === 'TemplateLiteral' && node.expressions.length === 0 ? node.quasis[0].value.cooked : null;
}

/**
 * `{ call, flag }` when `node` is a feature check like `this.feature?.isActive('v6.8.0.0')`, with `flag` the string
 * it checks, or `null` when the flag is no string literal. `null` when `node` is no feature check.
 * Use it to find every check, whatever flag it names.
 */
function featureCheckOf(node) {
    const call = unwrap(node);

    if (call?.type !== 'CallExpression') {
        return null;
    }

    const callee = unwrap(call.callee);
    const isCheck =
        callee?.type === 'MemberExpression' &&
        !callee.computed &&
        callee.property.name === 'isActive' &&
        isFeatureObject(callee.object);

    return isCheck ? { call, flag: stringValue(call.arguments[0]) } : null;
}

/**
 * The version a major flag stands for, as a `@deprecated tag:` marker names it: `v6.8.0` for `V6_8_0_0` and
 * `v6.8.0.0`. `null` for every other flag, such as a named flag like `DOCUMENT_GENERATION_REWORK`.
 */
function majorVersionOf(flag) {
    const [, major, minor] = MAJOR_FLAG.exec(flag.toUpperCase().replace(/[.:-]/g, '_')) ?? [];

    return major === undefined ? null : `v${major}.${minor}.0`;
}

/**
 * The version of the major flag `node` checks, `null` when it is no feature check of a major flag string.
 */
function checkedMajorVersion(node) {
    const flag = featureCheckOf(node)?.flag;

    return flag ? majorVersionOf(flag) : null;
}

/**
 * Whether `parent` takes `child` into a larger condition: `!`, `&&`, `||`, a side of a ternary, or a wrapper.
 * The test of a ternary is no operand of it, the ternary branches on it.
 */
function extendsCondition(parent, child) {
    switch (parent?.type) {
        case 'UnaryExpression':
            return parent.operator === '!';
        case 'LogicalExpression':
            return parent.operator !== '??';
        case 'ConditionalExpression':
            return parent.test !== child;
        default:
            return WRAPPERS.has(parent?.type);
    }
}

/**
 * The whole condition `node` is an operand of, like `!a && feature.isActive('v6.8.0.0')` for the check in it.
 * `node` itself when nothing combines it. Its parent tells what decides on the condition, like an `if`.
 */
function conditionOf(node) {
    let current = node;

    while (extendsCondition(current.parent, current)) {
        current = current.parent;
    }

    return current;
}

/**
 * The operands of a condition, with `!`, `&&`, `||`, ternaries and wrappers taken apart.
 */
function operandsOf(node) {
    const current = unwrap(node);

    if (current.type === 'UnaryExpression' && current.operator === '!') {
        return operandsOf(current.argument);
    }

    if (current.type === 'LogicalExpression' && current.operator !== '??') {
        return [
            ...operandsOf(current.left),
            ...operandsOf(current.right),
        ];
    }

    if (current.type === 'ConditionalExpression') {
        return [
            current.test,
            current.consequent,
            current.alternate,
        ].flatMap(operandsOf);
    }

    return [current];
}

/** `!` of a three-valued truth: unknown stays unknown. */
function not(value) {
    return value === null ? null : !value;
}

/** `&&` of two three-valued truths: one `false` decides. */
function and(a, b) {
    if (a === false || b === false) {
        return false;
    }

    return a === null || b === null ? null : true;
}

/** `||` of two three-valued truths: one `true` decides. */
function or(a, b) {
    return not(and(not(a), not(b)));
}

/**
 * The value of `node` once the major `version` is active: `true`, `false`, or `null` when other operands decide it.
 */
function evaluate(node, version) {
    const current = unwrap(node);

    if (current.type === 'UnaryExpression' && current.operator === '!') {
        return not(evaluate(current.argument, version));
    }

    if (current.type === 'LogicalExpression' && current.operator === '&&') {
        return and(evaluate(current.left, version), evaluate(current.right, version));
    }

    if (current.type === 'LogicalExpression' && current.operator === '||') {
        return or(evaluate(current.left, version), evaluate(current.right, version));
    }

    if (current.type === 'ConditionalExpression') {
        const test = evaluate(current.test, version);

        return test === null ? null : evaluate(test ? current.consequent : current.alternate, version);
    }

    return checkedMajorVersion(current) === version ? true : null;
}

/**
 * What `condition` is once a major is active: `{ version, value }` with `value` `true` or `false` when the major flag
 * decides it on its own, `null` when other operands keep it open. `version` is the major given, or else the first
 * one the condition checks; checks of other majors count as unknown. `null` when the condition checks no such major.
 *
 * @example
 * majorTruth(parse("!feature.isActive('v6.8.0.0') && hasTabs")); // { version: 'v6.8.0', value: false }
 * majorTruth(parse("feature.isActive('v6.8.0.0') && hasTabs")); // { version: 'v6.8.0', value: null }
 */
function majorTruth(condition, version = undefined) {
    const versions = operandsOf(condition).map(checkedMajorVersion).filter(Boolean);
    const checked = version ?? versions[0];

    return versions.includes(checked) ? { version: checked, value: evaluate(condition, checked) } : null;
}

/**
 * `majorTruth` of the condition of a directive in a template the Vue parser read, like `v-if`, `v-else-if` or
 * `v-show`. `null` for a directive without an expression.
 */
function directiveMajorTruth(attribute, version = undefined) {
    const expression = attribute?.value?.type === 'VExpressionContainer' ? attribute.value.expression : null;

    return expression ? majorTruth(expression, version) : null;
}

/**
 * `majorTruth` of a condition given as text, like the value of a `v-if` in a template read from disk.
 * `null` also when the text is no single expression.
 */
function textMajorTruth(text, version = undefined) {
    let program;

    try {
        program = espree.parse(`(${text})`, { ecmaVersion: 'latest' });
    } catch {
        return null;
    }

    const [statement] = program.body;
    const isExpression = program.body.length === 1 && statement.type === 'ExpressionStatement';

    return isExpression ? majorTruth(statement.expression, version) : null;
}

module.exports = {
    featureCheckOf,
    majorVersionOf,
    conditionOf,
    majorTruth,
    directiveMajorTruth,
    textMajorTruth,
};
