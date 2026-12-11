/**
 * @sw-package framework
 *
 * Checks `mt-colorpicker` for the props, events and slots of the old `sw-colorpicker` that are deprecated.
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
function handleMtColorpicker(context, node) {
    reportDeprecations(createReporter(context, 'mt-colorpicker'), node, DEPRECATIONS);
}

module.exports = { handleMtColorpicker };
