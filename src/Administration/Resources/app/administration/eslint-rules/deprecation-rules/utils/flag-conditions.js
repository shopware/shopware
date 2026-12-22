/**
 * @sw-package framework
 *
 * Reads the feature checks of the Administration, like `Shopware.Feature.isActive('V6_8_0_0')` in scripts and
 * `feature.isActive('v6.8.0.0')` in templates, and decides what a condition that checks a major flag is once that
 * major is active. Every operand other than the major flag is unknown, so a condition is decided only when the flag
 * decides it on its own. Then, at the major, one side of the branch stays and the other goes without rewriting logic.
 *
 * `scripts/generate-public-api/read/flag-conditions.ts` decides the same on the TypeScript AST, and the spec checks
 * that both agree. Unlike the generator, this module also follows the side of a ternary that a decided test picks,
 * and reads through the TypeScript non-null `!`, `as` and `satisfies`, which leave the generator's checks unknown.
 * `removingMajors()` has no counterpart in the generator, whose `guardStates()` follows only the `if` statements
 * around a node, so no parity case covers it.
 */

const { stringValue } = require('../upgrade-helpers/component-tags');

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
 * The major flag of a version as scripts write it, like `V6_8_0_0` for `v6.8.0`.
 */
function scriptFlag(version) {
    return `V${version.slice(1).replace(/\./g, '_')}_0`;
}

/**
 * The major flag of a version as templates write it, like `v6.8.0.0` for `v6.8.0`.
 */
function templateFlag(version) {
    return `${version}.0`;
}

/**
 * Whether the major `a` comes before or with the major `b`, like `v6.8.0` before `v6.9.0`.
 */
function isAtOrBefore(a, b) {
    const left = a.slice(1).split('.').map(Number);
    const right = b.slice(1).split('.').map(Number);
    const difference = left.map((part, position) => part - right[position]).find((delta) => delta !== 0);

    return (difference ?? 0) <= 0;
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
 * The operands of a condition in the order they run, with `!`, `&&`, `||`, ternaries and wrappers taken apart.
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
 * Whether a statement or block ends by leaving its function, so nothing after it runs.
 */
function endsWithExit(statement) {
    if (statement?.type === 'BlockStatement') {
        return endsWithExit(statement.body.at(-1));
    }

    return statement?.type === 'ReturnStatement' || statement?.type === 'ThrowStatement';
}

/**
 * The statements of a block, a `case` or the file, in order. Empty for any other node.
 * Use it to tell whether a node is a statement of its own, which can carry a marker, or part of one.
 */
function statementsOf(node) {
    switch (node.type) {
        case 'SwitchCase':
            return node.consequent;
        case 'BlockStatement':
        case 'StaticBlock':
        case 'Program':
            return node.body;
        default:
            return [];
    }
}

/**
 * The sides of an `if` or a ternary once the major its test checks is active: `kept` still runs, `removed` no longer
 * does, either may be `null` for an `if` without `else`. `null` when no major flag decides the test on its own.
 */
function decidedSides(branch) {
    const truth = majorTruth(branch.test);

    if (truth === null || truth.value === null) {
        return null;
    }

    return truth.value
        ? { version: truth.version, kept: branch.consequent, removed: branch.alternate }
        : { version: truth.version, kept: branch.alternate, removed: branch.consequent };
}

/**
 * The major whose active flag makes `statement` leave the function, so nothing after it runs, like `v6.8.0` for the
 * early exit `if (Shopware.Feature.isActive('V6_8_0_0')) { …; return; }`. `null` for other statements.
 */
function exitingMajor(statement) {
    const sides = statement.type === 'IfStatement' ? decidedSides(statement) : null;

    return sides?.kept && endsWithExit(sides.kept) ? sides.version : null;
}

/**
 * The major whose flag stops `child` from running, `null` when no major flag decides on it: `child` is the side
 * of an `if`, a ternary, `&&` or `||` that no longer runs once that major is active, or a statement after an early
 * exit of that major in the same block.
 */
function removingMajor(parent, child) {
    if ((parent.type === 'IfStatement' || parent.type === 'ConditionalExpression') && parent.test !== child) {
        const sides = decidedSides(parent);

        return sides?.removed === child ? sides.version : null;
    }

    if (parent.type === 'LogicalExpression' && parent.right === child && parent.operator !== '??') {
        const truth = majorTruth(parent.left);
        // `||` skips its right side once the left one is true, `&&` once it is false.
        const skippedWhen = parent.operator === '||';

        return truth?.value === skippedWhen ? truth.version : null;
    }

    const statements = statementsOf(parent);
    const before = statements.slice(0, Math.max(statements.indexOf(child), 0));

    return before.map(exitingMajor).find(Boolean) ?? null;
}

/**
 * The majors whose flag removes `node`, innermost first, like `['v6.8.0']`: `node` sits on a side of a branch that no
 * longer runs once that major is active, also behind an early exit or inside a function defined there.
 * Use it to tell whether code goes away in a major, like a statement marked for it. Empty when no major removes it.
 */
function removingMajors(node) {
    const majors = [];

    for (let child = node, parent = node.parent; parent; child = parent, parent = parent.parent) {
        const removing = removingMajor(parent, child);

        if (removing) {
            majors.push(removing);
        }
    }

    return majors;
}

module.exports = {
    unwrap,
    featureCheckOf,
    majorVersionOf,
    scriptFlag,
    templateFlag,
    isAtOrBefore,
    conditionOf,
    operandsOf,
    majorTruth,
    directiveMajorTruth,
    endsWithExit,
    statementsOf,
    removingMajors,
};
