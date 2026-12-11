/**
 * @sw-package framework
 *
 * Checks `mt-button` for the old `sw-button` usage: a missing "variant", the removed variant values
 * and the removed "router-link" prop.
 */

const { createReporter, findAttribute, findBoundAttribute, findPlainOrBoundAttribute } = require('./helper');

// Keyed by the old variant value. `ghost` variants keep their look with the new "ghost" prop.
const REMOVED_VARIANTS = new Map([
    [
        'ghost',
        {
            message:
                'The "variant" prop with value "ghost" is deprecated. Please use the "primary" prop in combination with "ghost" prop instead.',
            newValue: '"primary"',
            addGhostProp: true,
        },
    ],
    [
        'danger',
        {
            message: 'The "variant" prop with value "danger" is deprecated. Please use the "critical" prop instead.',
            newValue: '"critical"',
        },
    ],
    [
        'ghost-danger',
        {
            message:
                'The "variant" prop with value "ghost-danger" is deprecated. Please use the "critical" prop in combination with "ghost" prop instead.',
            newValue: '"critical"',
            addGhostProp: true,
        },
    ],
    [
        'contrast',
        {
            message: 'The "variant" prop with value "contrast" is deprecated without replacement.',
            newValue: '"TODO-Codemod-Variant-Contrast-Was-Removed"',
        },
    ],
    [
        'context',
        {
            message: 'The "variant" prop with value "context" is deprecated without replacement.',
            newValue: '"TODO-Codemod-Variant-Context-Was-Removed"',
        },
    ],
]);

/**
 * @param {RuleContext} context
 * @param {VElement} node
 */
function handleMtButton(context, node) {
    const report = createReporter(context, 'mt-button');
    const startTag = node.startTag;
    const variant = findAttribute(node, 'variant');

    // All reports of mt-button are on the element itself, so their order decides which fix wins
    if (!variant && !findBoundAttribute(node, 'variant')) {
        report(node, 'No variant defined. Please use the "secondary" prop instead.', (fixer) => {
            return fixer.insertTextAfterRange([startTag.range[0], startTag.range[1] - 1], ' variant="secondary"');
        });
    }

    const removedVariant = variant && REMOVED_VARIANTS.get(variant.value.value);
    if (removedVariant) {
        report(node, removedVariant.message, (fixer) => {
            const valueFix = fixer.replaceTextRange(variant.value.range, removedVariant.newValue);

            return removedVariant.addGhostProp ? [fixer.insertTextAfterRange(variant.range, ' ghost'), valueFix] : valueFix;
        });
    }

    // The "router-link" prop becomes a click listener that pushes the route
    const routerLink = findPlainOrBoundAttribute(node, 'router-link');
    if (routerLink) {
        report(node, 'The "router-link" prop is deprecated without replacement.', (fixer) => {
            // A bound route is used without its quotes, a plain route becomes a string
            const sourceText = context.getSourceCode().text;
            const route = routerLink.directive
                ? sourceText.slice(...routerLink.value.range).slice(1, -1)
                : `'${routerLink.value.value}'`;

            return fixer.replaceTextRange(routerLink.range, `@click="$router.push(${route})"`);
        });
    }
}

module.exports = { handleMtButton };
