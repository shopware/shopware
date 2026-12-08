/**
 * @sw-package framework
 *
 * Checks `mt-progress-bar` for the props and events of the old `sw-progress-bar` that are deprecated,
 * and for a missing "max-value", which had a default of 100 before.
 */

const { createReporter, findAttribute, findBoundAttribute, reportDeprecations } = require('./helper');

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
};

/**
 * @param {RuleContext} context
 * @param {VElement} node
 */
function handleMtProgressBar(context, node) {
    const report = createReporter(context, 'mt-progress-bar');
    const maxValueNames = [
        'max-value',
        'maxValue',
        'maxvalue',
    ];

    if (!findAttribute(node, ...maxValueNames) && !findBoundAttribute(node, ...maxValueNames)) {
        report(
            node,
            'The "max-value" prop has no default anymore. Set it to 100 to keep the previous behavior.',
            (fixer) => {
                const attributes = node.startTag.attributes;
                const insertAfter =
                    attributes.length > 0 ? attributes.at(-1).range[1] : node.startTag.range[0] + `<${node.rawName}`.length;

                return fixer.insertTextAfterRange([insertAfter, insertAfter], ' :max-value="100"');
            },
        );
    }

    reportDeprecations(report, node, DEPRECATIONS);
}

module.exports = { handleMtProgressBar };
