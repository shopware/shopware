/**
 * @sw-package framework
 *
 * Checks `mt-checkbox` for the props, events and slots of the old `sw-checkbox-field` that are deprecated.
 *
 * "v-model" (modelValue) is the current API. "v-model:checked" is deprecated at runtime,
 * but still used in many templates, so it cannot be flagged without a mass migration.
 */

const { createReporter, reportDeprecations, commentForSlotReplacedByProp } = require('./helper');

const DEPRECATIONS = {
    props: [
        { name: 'value', reportOnly: true, message: 'The "value" prop is deprecated. Use "v-model" instead.' },
        { name: 'id', message: 'The "id" prop is deprecated. Remove it without replacement.' },
        { name: 'ghostValue', message: 'The "ghostValue" prop is deprecated. Remove it without replacement.' },
        {
            name: 'partlyChecked',
            renameTo: 'partial',
            message: 'The "partlyChecked" prop is deprecated. Use "partial" instead.',
        },
        { name: 'padded', message: 'The "padded" prop is deprecated. Remove it without replacement.' },
    ],
    events: [
        {
            name: 'update:value',
            renameTo: 'update:modelValue',
            message: 'The "update:value" event is deprecated. Use "update:modelValue" instead.',
        },
    ],
    slots: [
        {
            name: 'hint',
            message: 'The "hint" slot is deprecated. Use the "label" prop instead.',
            replaceWith: commentForSlotReplacedByProp('hint', 'label'),
        },
    ],
};

/**
 * @param {RuleContext} context
 * @param {VElement} node
 */
function handleMtCheckbox(context, node) {
    reportDeprecations(createReporter(context, 'mt-checkbox'), node, DEPRECATIONS);
}

module.exports = { handleMtCheckbox };
