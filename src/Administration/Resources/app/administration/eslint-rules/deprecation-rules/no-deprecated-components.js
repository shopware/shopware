/**
 * @sw-package framework
 *
 * Converts deprecated `sw-*` components to their Meteor replacement and writes a codemod comment above the
 * converted tag. `sw-data-grid` has no drop-in replacement and only gets the comment.
 * `activatedComponents` limits the rule to some components, `fix: false` reports without fixing.
 * The upgrade runner registers the rule a second time as `no-deprecated-components-6-8` with other components.
 *
 * @type {import('eslint').Rule.RuleModule}
 */

// The components whose replacement has another name; the others only swap the prefix (`sw-card` → `mt-card`).
const RENAMED = new Map([
    ['sw-switch-field', 'mt-switch'],
    ['sw-checkbox-field', 'mt-checkbox'],
    ['sw-textarea-field', 'mt-textarea'],
    ['sw-select-field', 'mt-select'],
    ['sw-alert', 'mt-banner'],
    ['sw-popover', 'mt-floating-ui'],
]);

const SAME_NAME = [
    'sw-button',
    'sw-icon',
    'sw-colorpicker',
    'sw-card',
    'sw-text-field',
    'sw-number-field',
    'sw-url-field',
    'sw-loader',
    'sw-tabs',
    'sw-datepicker',
    'sw-skeleton-bar',
    'sw-email-field',
    'sw-password-field',
    'sw-progress-bar',
];

const DEFAULT_COMPONENTS = [
    'sw-button',
    'sw-icon',
    'sw-colorpicker',
    'sw-card',
    'sw-text-field',
    'sw-number-field',
    'sw-url-field',
    'sw-loader',
    'sw-tabs',
    'sw-datepicker',
    'sw-skeleton-bar',
    'sw-email-field',
    'sw-password-field',
    'sw-progress-bar',
    'sw-switch-field',
    'sw-checkbox-field',
    'sw-textarea-field',
    'sw-select-field',
    'sw-alert',
    'sw-popover',
    'sw-data-grid',
];

const DATA_GRID = 'sw-data-grid';
const DATA_GRID_COMMENT = '<!-- TODO Codemod: This component need to be manually replaced with mt-data-table -->';

function replacementOf(name) {
    if (RENAMED.has(name)) {
        return RENAMED.get(name);
    }

    return SAME_NAME.includes(name) ? name.replace('sw-', 'mt-') : null;
}

module.exports = {
    meta: {
        type: 'problem',
        fixable: 'code',
        docs: {
            description: 'No usage of deprecated components',
            recommended: true,
        },
        schema: [
            {
                type: 'object',
                properties: {
                    fix: { type: 'boolean' },
                    activatedComponents: { type: 'array', items: { type: 'string' } },
                },
            },
        ],
    },

    /** @param {import('eslint').Rule.RuleContext} context */
    create(context) {
        const enableFix = context.options?.[0]?.fix ?? true;
        const activatedComponents = context.options?.[0]?.activatedComponents ?? DEFAULT_COMPONENTS;

        return context.sourceCode.parserServices.defineTemplateBodyVisitor({
            VElement(node) {
                const name = node.name;

                if (!activatedComponents.includes(name)) {
                    return;
                }

                const indentation = ' '.repeat(node.loc.start.column);
                const nameRange = [node.startTag.range[0], node.startTag.range[0] + name.length + 1];
                const replacement = replacementOf(name);

                if (replacement) {
                    context.report({
                        loc: node.loc,
                        message: `"${name}" is deprecated. Please use "${replacement}" instead.`,
                        *fix(fixer) {
                            if (!enableFix) {
                                return;
                            }

                            yield fixer.replaceTextRange(nameRange, `<${replacement}`);

                            if (!node.startTag.selfClosing) {
                                yield fixer.replaceTextRange(node.endTag.range, `</${replacement}>`);
                            }

                            yield fixer.insertTextBeforeRange(
                                nameRange,
                                `<!-- TODO Codemod: Converted from ${name} - please check if everything works correctly -->\n${indentation}`,
                            );
                        },
                    });

                    return;
                }

                if (name !== DATA_GRID) {
                    return;
                }

                // Crashes for an `sw-data-grid` on the first line, as it always did
                const lineAbove = context.sourceCode.text.split('\n')[node.loc.start.line - 2];

                if (lineAbove.includes(DATA_GRID_COMMENT)) {
                    return;
                }

                context.report({
                    loc: node.loc,
                    message: `"${DATA_GRID}" is deprecated. Please use "mt-data-table" instead.`,
                    *fix(fixer) {
                        if (enableFix) {
                            yield fixer.insertTextBeforeRange(nameRange, `${DATA_GRID_COMMENT}\n${indentation}`);
                        }
                    },
                });
            },
        });
    },
};
