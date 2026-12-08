/**
 * @sw-package framework
 *
 * Checks `mt-datepicker` for the props, events and slots of the old `sw-datepicker` that are deprecated.
 */

const { createReporter, reportDeprecations, commentForSlotReplacedByProp } = require('./helper');

const DEPRECATIONS = {
    props: [
        { name: 'value', renameTo: 'model-value', message: 'The "value" prop is deprecated. Use "model-value" instead.' },
    ],
    vModelValue: 'The "v-model:value" binding is deprecated. Use "v-model" instead.',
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
function handleMtDatepicker(context, node) {
    reportDeprecations(createReporter(context, 'mt-datepicker'), node, DEPRECATIONS);
}

module.exports = { handleMtDatepicker };
