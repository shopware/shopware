/**
 * @sw-package framework
 *
 * Reports `if` statements and ternaries on `isCompatEnabled()` of the Vue 3 compat build and keeps only the
 * branch that runs without compat mode.
 */

const MESSAGE = 'Feature flag condition should be removed';

function isCompatEnabledCall(node) {
    const call = node.type === 'UnaryExpression' && node.operator === '!' ? node.argument : node;

    if (call.type !== 'CallExpression' || call.callee.type !== 'MemberExpression') {
        return false;
    }

    const { object, property } = call.callee;

    return property.name === 'isCompatEnabled' && (object.type === 'ThisExpression' || object.name === 'compatUtils');
}

/**
 * The text of a kept branch without its braces. Every line loses its indentation.
 */
function unwrapBlock(node, sourceCode) {
    return sourceCode
        .getText(node)
        .replace(/^\s*{\s*([\s\S]*?)\s*}\s*$/, '$1')
        .split('\n')
        .map((line) => line.trim())
        .join('\n');
}

/** @type {import('eslint').Rule.RuleModule} */
module.exports = {
    meta: {
        type: 'suggestion',
        docs: {
            description: 'Remove compat mode conditions and keep non-compat version',
            category: 'Best Practices',
            recommended: false,
        },
        schema: [
            {
                enum: [
                    'disableFix',
                    'enableFix',
                ],
            },
        ],
        fixable: 'code',
    },
    create(context) {
        const { sourceCode } = context;

        function report(node, fix) {
            context.report({
                node,
                message: MESSAGE,
                fix(fixer) {
                    if (context.options.includes('disableFix')) {
                        return undefined;
                    }

                    return fix(fixer);
                },
            });
        }

        return {
            IfStatement(node) {
                if (!isCompatEnabledCall(node.test)) {
                    return;
                }

                report(node, (fixer) => {
                    // `if (!isCompatEnabled())` keeps its consequent, `if (isCompatEnabled())` its else branch
                    const kept = node.test.type === 'UnaryExpression' ? node.consequent : node.alternate;

                    return kept ? fixer.replaceText(node, unwrapBlock(kept, sourceCode)) : fixer.remove(node);
                });
            },
            ConditionalExpression(node) {
                if (!isCompatEnabledCall(node.test)) {
                    return;
                }

                // Unlike an `if`, a negated ternary keeps its alternate too, which is the compat branch there
                report(node, (fixer) => fixer.replaceText(node, sourceCode.getText(node.alternate)));
            },
        };
    },
};
