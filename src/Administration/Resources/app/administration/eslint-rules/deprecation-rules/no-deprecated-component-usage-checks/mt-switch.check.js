/**
 * @sw-package framework
 *
 * Checks `mt-switch` for the props and slots of the old `sw-switch-field` that were removed.
 */

const { createReporter, findDirective, reportDeprecations, commentForSlotReplacedByProp } = require('./helper');

const DEPRECATIONS = {
    props: [
        {
            name: 'noMarginTop',
            renameTo: 'removeTopMargin',
            message: 'The "noMarginTop" prop is removed. Use "removeTopMargin" instead.',
        },
        { name: 'size', message: 'The "size" prop is removed with no replacement.' },
        { name: 'id', message: 'The "id" prop is removed with no replacement.' },
        { name: 'value', renameTo: 'model-value', message: 'The "value" prop is removed. Use "model-value" instead.' },
        { name: 'ghostValue', message: 'The "ghostValue" prop is removed.' },
        { name: 'padded', message: 'The "padded" prop is removed.' },
        { name: 'partlyChecked', message: 'The "partlyChecked" prop is removed.' },
    ],
    slots: [
        {
            name: 'label',
            message: 'The "label" slot is removed. Use the "label" prop instead.',
            replaceWith: commentForSlotReplacedByProp('label', 'label'),
        },
        {
            name: 'hint',
            message: 'The "hint" slot is removed with no replacement.',
            replaceWith: () => '<!-- Slot "hint" was removed with no replacement. -->',
        },
    ],
};

/**
 * @param {RuleContext} context
 * @param {VElement} node
 */
function handleMtSwitch(context, node) {
    const report = createReporter(context, 'mt-switch');

    // Reported before the slots, so that its error wins when both fixes throw
    const vModelValue = findDirective(node, 'model', 'value');
    if (vModelValue) {
        report(vModelValue, 'The "value" prop is removed. Use "v-model" instead.', (fixer) => {
            // The fix used to read the bound expression, so a `v-model:value` without a value still throws
            vModelValue.value.range.at(0);

            return fixer.replaceText(vModelValue.key, 'v-model');
        });
    }

    reportDeprecations(report, node, DEPRECATIONS);
}

module.exports = { handleMtSwitch };
