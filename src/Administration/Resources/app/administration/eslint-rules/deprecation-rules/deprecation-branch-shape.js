/**
 * @sw-package framework
 *
 * Keeps every check of a major flag in a shape the major removes mechanically: a branch the flag decides on its own,
 * with a `@deprecated tag:` marker of the flag's major directly above it. At the major, the side that runs with the
 * flag active stays and the rest goes, without rewriting logic. The shapes are listed in
 * coding-guidelines/administration/feature-flags-and-deprecations.md.
 */

const { createJiti } = require('jiti');
const { featureCheckOf, majorVersionOf, conditionOf, majorTruth } = require('./utils/flag-conditions');

// The marker grammar is TypeScript so the public API generator can reuse it, jiti loads it into this CommonJS plugin.
const { parseMarkers, parseTemplateMarkers } = createJiti(__filename)('./utils/api-markers.ts');

/** The directives that render or show an element on a condition of their own. */
const BRANCH_DIRECTIVES = new Set([
    'if',
    'show',
]);

/** The directive of a later link in a `v-if` chain. */
const ELSE_IF_DIRECTIVE = 'else-if';

/**
 * An interpolation and a feature check of a literal flag in it. The Vue parser keeps interpolations of Twig files as
 * text, so these checks never reach the `CallExpression` visitor.
 */
const INTERPOLATION = /\{\{([\s\S]*?)\}\}/g;
const INTERPOLATED_CHECK = /(?<![\w$])\$?feature\??\.isActive(?:\?\.)?\(\s*(['"`])([^'"`]+)\1\s*\)/i;

/** Statements and members a marker of a ternary goes above, the innermost one around the ternary. */
const MARKER_HOLDER = /Statement$|Declaration$|^Property$|^PropertyDefinition$/;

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
 * Whether `node` is a function, where a ternary in an expression body has no statement to carry its marker.
 */
function isFunction(node) {
    return ['FunctionExpression', 'ArrowFunctionExpression', 'FunctionDeclaration'].includes(node.type);
}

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
 * How the script or template around `condition` uses it, see `USAGE`.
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
 * The node of a script the marker of a branch goes above: the `if` or the short-circuit statement itself, and for a
 * ternary the innermost statement or member around it. A ternary in an arrow body carries the marker itself.
 */
function scriptMarkerAnchor(condition) {
    const { parent } = condition;

    if (parent.type !== 'ConditionalExpression') {
        return parent;
    }

    for (let current = parent.parent; current; current = current.parent) {
        if (isFunction(current)) {
            return parent;
        }

        if (MARKER_HOLDER.test(current.type)) {
            return current;
        }
    }

    return parent;
}

/**
 * The function the script node runs in, `null` at the top level of the file.
 */
function enclosingFunction(node) {
    for (let current = node.parent; current; current = current.parent) {
        if (isFunction(current)) {
            return current;
        }
    }

    return null;
}

/**
 * The declaration whose doc comment describes `fn`: the member of an object or class it is the value of, the
 * function declaration itself, or the variable it initialises. `null` for a callback or another inline function.
 */
function memberOf(fn) {
    const { parent } = fn;

    if (fn.type === 'FunctionDeclaration') {
        return fn;
    }

    if (['Property', 'MethodDefinition', 'PropertyDefinition'].includes(parent.type) && parent.value === fn) {
        return parent;
    }

    return parent.type === 'VariableDeclarator' && parent.init === fn ? parent.parent : null;
}

/**
 * The node of a template the marker of a branch goes above: the element whose attribute holds the condition, or the
 * interpolation that holds it.
 */
function templateMarkerAnchor(condition) {
    for (let current = condition.parent; current; current = current.parent) {
        if (current.type === 'VAttribute') {
            return current.parent.parent;
        }

        if (current.type === 'VExpressionContainer' && current.parent?.type === 'VElement') {
            return current;
        }
    }

    return condition;
}

/**
 * The branch a report suggests instead, written with the check as the code has it.
 */
function suggestedShape(checkText, inTemplate) {
    if (inTemplate) {
        return `<template v-if="!${checkText}">…</template><template v-else>…</template>`;
    }

    return `if (!${checkText}) { …; return; }`;
}

/**
 * Where the Twig and HTML comments right before `offset` start, with only whitespace between them.
 * `offset` itself when no comment stands right before it.
 */
function commentRunStart(text, offset) {
    let start = offset;

    for (;;) {
        const before = text.slice(0, start).trimEnd();
        const opener = before.endsWith('#}') ? '{#' : before.endsWith('-->') ? '<!--' : null;
        const openerStart = opener ? before.lastIndexOf(opener) : -1;

        if (openerStart < 0) {
            return start;
        }

        start = openerStart;
    }
}

/**
 * The versions of the well-formed `@deprecated tag:` markers among `matches`. `valid-api-markers` reports the
 * malformed ones.
 */
function deprecatedVersions(matches) {
    return matches
        .map((match) => match.marker)
        .filter((marker) => marker?.tag === 'deprecated')
        .map((marker) => marker.version);
}

/** @type {import('eslint').Rule.RuleModule} */
module.exports = {
    meta: {
        type: 'problem',

        docs: {
            description:
                'A major flag check is a branch the flag decides on its own, with a removal marker above it, ' +
                'so the major removes it mechanically',
            recommended: true,
            url: 'https://github.com/shopware/shopware/blob/trunk/coding-guidelines/administration/feature-flags-and-deprecations.md#removable-flag-branches',
        },

        schema: [],

        messages: {
            undetermined:
                '`{{condition}}` stays open once {{flag}} is active, so the major cannot remove the branch ' +
                'mechanically. Branch on the flag alone and keep the rest inside: {{shape}}.',
            flagAsValue:
                'This check of {{flag}} is read as a value, so the major cannot remove the code it switches ' +
                'mechanically. Branch on the flag where that code is: {{shape}}.',
            elseIfLink:
                'This check of {{flag}} is a later link of an else-if chain, so the major cannot remove it without ' +
                'rewriting the chain. Branch on the flag around the whole chain: {{shape}}.',
            nonLiteralFlag:
                "Write the flag as a string literal, like `isActive('V6_8_0_0')`, so lint sees which flag decides " +
                'the branch.',
            missingMarker: 'Mark this branch of {{flag}} for removal with `{{marker}}` directly above it.',
            markerVersion:
                'This branch checks {{flag}}, but its marker names {{announced}}. ' +
                'Write `@deprecated tag:{{version}}` instead.',
        },
    },

    create(context) {
        const { sourceCode } = context;
        // A condition with two checks, like `isActive(A) || isActive(B)`, is reported once.
        const checkedConditions = new Set();

        /**
         * The `@deprecated tag:` versions of the comments directly above a script node, or above the export of it.
         */
        function leadingMarkerVersions(node) {
            const commented = node.parent?.type.startsWith('Export') ? node.parent : node;

            return sourceCode
                .getCommentsBefore(commented)
                .flatMap((comment) => deprecatedVersions(parseMarkers(comment.value)));
        }

        /**
         * The `@deprecated tag:` versions that mark the branch at `anchor`: the comments directly above it, or else
         * the doc comment of the member the branch runs in, which the major deletes as a whole.
         */
        function markerVersionsAbove(anchor, inTemplate) {
            if (inTemplate) {
                const start = commentRunStart(sourceCode.text, anchor.range[0]);

                return deprecatedVersions(parseTemplateMarkers(sourceCode.text.slice(start, anchor.range[0])));
            }

            const own = leadingMarkerVersions(anchor);

            if (own.length > 0) {
                return own;
            }

            const fn = enclosingFunction(anchor);
            const member = fn ? memberOf(fn) : null;

            return member ? leadingMarkerVersions(member) : [];
        }

        /**
         * Reports a decided branch whose marker is missing or names another major than the flag.
         */
        function checkMarker(condition, check, version, inTemplate) {
            const anchor = inTemplate ? templateMarkerAnchor(condition) : scriptMarkerAnchor(condition);
            const versions = markerVersionsAbove(anchor, inTemplate);

            if (versions.includes(version)) {
                return;
            }

            if (versions.length > 0) {
                context.report({
                    node: condition,
                    messageId: 'markerVersion',
                    data: { flag: check.flag, version, announced: versions.join(', ') },
                });

                return;
            }

            const marker = inTemplate
                ? `{# @deprecated tag:${version} - <what the major removes> #}`
                : `// @deprecated tag:${version} - <what the major removes>`;

            context.report({ node: condition, messageId: 'missingMarker', data: { flag: check.flag, marker } });
        }

        /**
         * Reports a condition around a major flag check that the major cannot remove mechanically as it is.
         */
        function checkCondition(condition, check, inTemplate) {
            const usage = usageOf(condition);
            const data = { flag: check.flag, shape: suggestedShape(sourceCode.getText(check.call), inTemplate) };

            if (usage !== USAGE.branch) {
                const messageId = usage === USAGE.value ? 'flagAsValue' : 'elseIfLink';

                context.report({ node: condition, messageId, data });

                return;
            }

            const { version, value } = majorTruth(condition, majorVersionOf(check.flag));

            if (value === null) {
                const text = sourceCode.getText(condition).replace(/\s+/g, ' ');

                context.report({ node: condition, messageId: 'undetermined', data: { ...data, condition: text } });

                return;
            }

            checkMarker(condition, check, version, inTemplate);
        }

        /**
         * Checks a feature call of the script or the template.
         */
        function checkCall(call, inTemplate) {
            const check = featureCheckOf(call);

            if (!check) {
                return;
            }

            if (check.flag === null) {
                context.report({ node: call.arguments[0] ?? call, messageId: 'nonLiteralFlag' });

                return;
            }

            const condition = conditionOf(call);

            if (majorVersionOf(check.flag) === null || checkedConditions.has(condition)) {
                return;
            }

            checkedConditions.add(condition);
            checkCondition(condition, check, inTemplate);
        }

        /**
         * Reports a major flag check in an interpolation of a Twig template, which no branch decides on.
         */
        function checkInterpolations(text) {
            [...text.value.matchAll(INTERPOLATION)].forEach(([, expression]) => {
                const [checkText, , flag] = INTERPOLATED_CHECK.exec(expression) ?? [];

                if (flag && majorVersionOf(flag)) {
                    const data = { flag, shape: suggestedShape(checkText, true) };

                    context.report({ node: text, messageId: 'flagAsValue', data });
                }
            });
        }

        const scriptVisitor = {
            CallExpression: (call) => checkCall(call, false),
        };

        if (!sourceCode.parserServices?.defineTemplateBodyVisitor) {
            return scriptVisitor;
        }

        return sourceCode.parserServices.defineTemplateBodyVisitor(
            {
                CallExpression: (call) => checkCall(call, true),
                VText: checkInterpolations,
            },
            scriptVisitor,
        );
    },
};
