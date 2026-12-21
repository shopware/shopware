/**
 * @sw-package framework
 *
 * Tells how the code around a major flag check uses its condition: as a branch the major can remove, or in a shape
 * that keeps the major from removing it mechanically. `deprecation-branch-shape` rejects the latter, and the major
 * sweep leaves them for a person.
 */

const { majorVersionOf } = require('./flag-conditions');

/** The directives that render or show an element on a condition of their own. */
const BRANCH_DIRECTIVES = new Set([
    'if',
    'show',
]);

/** The directive of a later link in a `v-if` chain. */
const ELSE_IF_DIRECTIVE = 'else-if';

/**
 * An interpolation and a feature check of a literal flag in it. The Vue parser keeps interpolations of Twig files as
 * text, so these checks never reach a `CallExpression` visitor.
 */
const INTERPOLATION = /\{\{([\s\S]*?)\}\}/g;
const INTERPOLATED_CHECK = /(?<![\w$])\$?feature\??\.isActive(?:\?\.)?\(\s*(['"`])([^'"`]+)\1\s*\)/i;

/**
 * How the condition around a major flag check is used.
 * `branch`: an `if`, a ternary, a short-circuit statement, `v-if` or `v-show` decides on it.
 * `elseIfLink`: a later link of an `else if` or `v-else-if` chain decides on it.
 * `value`: anything else reads it, like a `return`, an assignment, an argument or a `??`.
 */
const USAGE = {
    branch: 'branch',
    elseIfLink: 'elseIfLink',
    value: 'value',
};

/**
 * The name of the directive whose expression `container` is, like `if` for `v-if`; `null` for an interpolation,
 * an argument directive like `:value`, or no directive.
 */
function directiveNameOf(container) {
    const attribute = container.parent;
    const isPlainDirective = attribute?.type === 'VAttribute' && attribute.directive && !attribute.key.argument;

    return isPlainDirective ? attribute.key.name.name : null;
}

/**
 * How the script or template around `condition` uses it, see `USAGE`. `condition` is the whole condition around a
 * feature check, see `conditionOf()` of `flag-conditions.js`.
 */
function usageOf(condition) {
    const { parent } = condition;

    if (parent.type === 'IfStatement' && parent.test === condition) {
        const isLaterLink = parent.parent.type === 'IfStatement' && parent.parent.alternate === parent;

        return isLaterLink ? USAGE.elseIfLink : USAGE.branch;
    }

    if (parent.type === 'ConditionalExpression' && parent.test === condition) {
        return USAGE.branch;
    }

    if (parent.type === 'ExpressionStatement' && condition.type === 'LogicalExpression') {
        return USAGE.branch;
    }

    if (parent.type === 'VExpressionContainer') {
        const directive = directiveNameOf(parent);

        if (directive === ELSE_IF_DIRECTIVE) {
            return USAGE.elseIfLink;
        }

        return BRANCH_DIRECTIVES.has(directive) ? USAGE.branch : USAGE.value;
    }

    return USAGE.value;
}

/**
 * The major flag checks in the interpolations of a text of a Twig template, as `{ checkText, flag }`. No branch
 * decides on them, so they are read as values.
 */
function interpolatedMajorChecks(text) {
    return [...text.value.matchAll(INTERPOLATION)]
        .map(([, expression]) => INTERPOLATED_CHECK.exec(expression))
        .filter((match) => match && majorVersionOf(match[2]))
        .map(([checkText, , flag]) => ({ checkText, flag }));
}

module.exports = {
    USAGE,
    usageOf,
    interpolatedMajorChecks,
};
