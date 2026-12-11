/**
 * @sw-package framework
 *
 * Checks `sw-entity-listing` for the deprecated "items" prop, which is renamed to "data-source".
 */

const { createReporter, findPlainOrBoundAttribute } = require('./helper');

/**
 * @param {RuleContext} context
 * @param {VElement} node
 */
function handleSwEntityListing(context, node) {
    const report = createReporter(context, 'sw-entity-listing');
    const items = findPlainOrBoundAttribute(node, 'items');

    if (items) {
        report(
            items,
            'The "items" prop is deprecated and will be removed in v6.8.0. Please use "data-source" instead.',
            (fixer) => {
                // The whole key is replaced, so `v-bind:items` becomes `:data-source` as well
                return fixer.replaceTextRange(items.key.range, items.directive ? ':data-source' : 'data-source');
            },
        );
    }
}

module.exports = { handleSwEntityListing };
