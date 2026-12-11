/**
 * @sw-package framework
 *
 * Checks `mt-floating-ui` for a missing "isOpened" prop: unlike `sw-popover`, it is closed by default.
 */

const { createReporter, findAttribute, findBoundAttribute, spellings } = require('./helper');

/**
 * @param {RuleContext} context
 * @param {VElement} node
 */
function handleMtFloatingUi(context, node) {
    const report = createReporter(context, 'mt-floating-ui');
    const names = spellings('isOpened');

    if (findAttribute(node, ...names) || findBoundAttribute(node, ...names)) {
        return;
    }

    report(
        node,
        'The floating-ui is not opened by default. Please set the "isOpened" prop to "true" to maintain backward compatibility.',
        (fixer) => {
            const afterTagName = node.startTag?.range[0] + '<mt-floating-ui'.length;

            return fixer.insertTextAfterRange([afterTagName, afterTagName], ' :isOpened="true"');
        },
    );
}

module.exports = { handleMtFloatingUi };
