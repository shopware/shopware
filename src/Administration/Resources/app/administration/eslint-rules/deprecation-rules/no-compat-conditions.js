/**
 * @sw-package framework
 */

const { replaceStatement, ternarySideText } = require('./utils/branch-fixes');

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
                enum: ['disableFix', 'enableFix'],
            }
        ],
        fixable: 'code',
    },
    create(context) {
        const sourceCode = context.getSourceCode();

        function isCompatEnabledCall(node) {
            if (node.type === 'UnaryExpression' && node.operator === '!') {
                node = node.argument;
            }
            return (
                (
                    node.type === 'CallExpression' &&
                    (
                        (
                            node.callee.type === 'MemberExpression' &&
                            node.callee.object.type === 'ThisExpression' &&
                            node.callee.property.name === 'isCompatEnabled') ||
                        (
                            node.callee.type === 'MemberExpression' &&
                            node.callee.object.name === 'compatUtils' &&
                            node.callee.property.name === 'isCompatEnabled'
                        )
                    )
                )
            );
        }

        return {
            IfStatement(node) {
                if (isCompatEnabledCall(node.test)) {
                    context.report({
                        node,
                        message: 'Feature flag condition should be removed',
                        fix() {
                            if (context.options.includes('disableFix')) return;

                            let replacementNode;
                            if (node.test.type === 'UnaryExpression' && node.test.operator === '!') {
                                replacementNode = node.consequent;
                            } else {
                                replacementNode = node.alternate;
                            }

                            return replaceStatement(sourceCode, node, replacementNode);
                        },
                    });
                }
            },
            ConditionalExpression(node) {
                if (isCompatEnabledCall(node.test)) {
                    context.report({
                        node,
                        message: 'Feature flag condition should be removed',
                        fix() {
                            if (context.options.includes('disableFix')) return;
                            return { range: node.range, text: ternarySideText(sourceCode.text, node, node.alternate) };
                        },
                    });
                }
            },
        };
    },
};
