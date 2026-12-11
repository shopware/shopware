/**
 * @sw-package framework
 *
 * Checks `mt-number-field` for the props, events and slots of the old `sw-number-field` that are deprecated.
 */

const { createReporter, reportDeprecations, commentForSlotReplacedByProp } = require('./helper');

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
    ],
};

/**
 * @param {RuleContext} context
 * @param {VElement} node
 */
function handleMtNumberField(context, node) {
    reportDeprecations(createReporter(context, 'mt-number-field'), node, DEPRECATIONS);
}

module.exports = { handleMtNumberField };
