/**
 * @sw-package framework
 *
 * Checks `mt-url-field` for the props, events and slots of the old `sw-url-field` that are deprecated.
 */

const { createReporter, reportDeprecations, commentForSlotReplacedByProp, slotText } = require('./helper');

const DEPRECATIONS = {
    props: [
        { name: 'value', renameTo: 'model-value', message: 'The "value" prop is deprecated. Use "model-value" instead.' },
    ],
    vModelValue: 'The "value" prop is deprecated. Use "model-value" instead.',
    events: [
        {
            name: 'update:value',
            renameTo: 'update:model-value',
            message: 'The "update:value" event is deprecated. Use "update:mode-value" instead.',
        },
    ],
    slots: [
        {
            name: 'label',
            message: 'The "label" slot is deprecated. Use the "label" prop instead.',
            replaceWith: commentForSlotReplacedByProp('label', 'label'),
        },
        {
            name: 'hint',
            message: 'The "hint" slot is deprecated.',
            replaceWith: (slot) =>
                `<!-- Slot "hint" was removed without replacement. Previous value was: ${slotText(slot)} -->`,
        },
    ],
};

/**
 * @param {RuleContext} context
 * @param {VElement} node
 */
function handleMtUrlField(context, node) {
    reportDeprecations(createReporter(context, 'mt-url-field'), node, DEPRECATIONS);
}

module.exports = { handleMtUrlField };
