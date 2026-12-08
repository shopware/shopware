/**
 * @sw-package framework
 *
 * Checks `mt-banner` for the props, variants and slots of the old `sw-alert` that are deprecated.
 */

const { createReporter, findAttribute, findSlotTemplate, spellings } = require('./helper');

const RENAMED_VARIANTS = new Map([
    ['warning', 'attention'],
    ['error', 'critical'],
    ['success', 'positive'],
]);

/**
 * @param {RuleContext} context
 * @param {VElement} node
 */
function handleMtBanner(context, node) {
    const report = createReporter(context, 'mt-banner');

    const notificationIndex = findAttribute(node, ...spellings('notificationIndex'));
    if (notificationIndex) {
        report(notificationIndex, 'The "notificationIndex" prop is deprecated. Use "bannerIndex" instead.', (fixer) => {
            return fixer.replaceText(notificationIndex.key, 'bannerIndex');
        });
    }

    const appearance = findAttribute(node, 'appearance');
    if (appearance) {
        report(appearance, 'The "appearance" prop is deprecated. Remove it.', (fixer) => fixer.remove(appearance));
    }

    const showIcon = findAttribute(node, ...spellings('showIcon'));
    if (showIcon) {
        report(showIcon, 'The "showIcon" prop is deprecated. Use "hideIcon" instead.', (fixer) => {
            // A "showIcon" without a value is the default, as "hideIcon" is false by default
            if (!showIcon.value) {
                return fixer.remove(showIcon);
            }

            return fixer.replaceText(showIcon, `hide-icon="!(${showIcon.value.value})"`);
        });
    }

    // Throws for a "variant" without a value, like before the refactoring
    const variant = node.startTag.attributes.find((attr) => {
        return attr.key.name === 'variant' && RENAMED_VARIANTS.has(attr.value.value);
    });
    if (variant) {
        const newVariant = RENAMED_VARIANTS.get(variant.value.value);
        report(
            variant,
            `The value "${variant.value.value}" for prop "variant" is deprecated. Use "${newVariant}" instead.`,
            (fixer) => {
                return fixer.replaceText(variant.value, `"${newVariant}"`);
            },
        );
    }

    const actionsSlot = findSlotTemplate(node, 'actions');
    if (actionsSlot) {
        report(actionsSlot, 'The "actions" slot is deprecated. Remove it.', (fixer) => {
            return fixer.replaceText(actionsSlot, '<!-- Slot "actions" was removed and has no replacement. -->');
        });
    }
}

module.exports = { handleMtBanner };
