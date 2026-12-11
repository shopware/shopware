/**
 * @sw-package framework
 *
 * Checks `mt-password-field` for the props, events and slots of the old `sw-password-field` that are deprecated.
 */

const { createReporter, findAttribute, reportDeprecations, commentForSlotReplacedByProp } = require('./helper');

const DEPRECATIONS = {
    props: [
        { name: 'value', renameTo: 'model-value', message: 'The "value" prop is deprecated. Use "model-value" instead.' },
        { name: 'isInvalid', message: 'The "isInvalid" prop is deprecated. Remove it.' },
    ],
    vModelValue: 'The "value" prop is deprecated. Use "model-value" instead.',
    events: [
        {
            name: 'update:value',
            renameTo: 'update:model-value',
            message: 'The "update:value" event is deprecated. Use "update:mode-value" instead.',
        },
        { name: 'base-field-mounted', message: 'The "base-field-mounted" event is deprecated. Remove it.' },
    ],
    slots: [
        {
            name: 'label',
            message: 'The "label" slot is deprecated. Use the "label" prop instead.',
            replaceWith: commentForSlotReplacedByProp('label', 'label'),
        },
        {
            name: 'hint',
            message: 'The "hint" slot is deprecated. Use the "hint" prop instead.',
            replaceWith: commentForSlotReplacedByProp('hint', 'hint'),
        },
    ],
};

/**
 * @param {RuleContext} context
 * @param {VElement} node
 */
function handleMtPasswordField(context, node) {
    const report = createReporter(context, 'mt-password-field');

    reportDeprecations(report, node, DEPRECATIONS);

    const size = findAttribute(node, 'size');
    if (size?.value?.value === 'medium') {
        report(size, 'The "size" prop value "medium" is deprecated. Use "default" instead.', (fixer) => {
            return fixer.replaceText(size.value, '"default"');
        });
    }
}

module.exports = { handleMtPasswordField };
