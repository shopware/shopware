/**
 * @sw-package framework
 *
 * Checks `mt-icon` for the removed "small" and "large" props, which become a "size".
 * Icons without any size are not reported: setting the new default of 24px could break the styling of extensions.
 */

const { createReporter, findAttribute, findBoundAttribute } = require('./helper');

const REMOVED_SIZE_PROPS = [
    { name: 'small', size: '16px' },
    { name: 'large', size: '32px' },
];

/**
 * @param {RuleContext} context
 * @param {VElement} node
 */
function handleMtIcon(context, node) {
    const report = createReporter(context, 'mt-icon');
    const hasSize = findAttribute(node, 'size') || findBoundAttribute(node, 'size');

    // All reports of mt-icon are on the element itself, so their order decides which fix wins
    REMOVED_SIZE_PROPS.forEach(({ name, size }) => {
        const message = `The "${name}" prop is deprecated. Please use the "size" prop with value "${size}" instead.`;

        [
            findAttribute(node, name),
            findBoundAttribute(node, name),
        ].forEach((attribute) => {
            if (!attribute) {
                return;
            }

            report(node, message, (fixer) => {
                if (hasSize) {
                    return fixer.removeRange(attribute.range);
                }

                return [
                    fixer.insertTextAfterRange(attribute.range, `size="${size}"`),
                    fixer.removeRange(attribute.range),
                ];
            });
        });
    });
}

module.exports = { handleMtIcon };
