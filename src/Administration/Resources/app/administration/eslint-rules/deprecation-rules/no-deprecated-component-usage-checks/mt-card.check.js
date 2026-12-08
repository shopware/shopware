/**
 * @sw-package framework
 *
 * Checks `mt-card` for the removed "ai-badge" prop, which becomes a badge in the "title" slot,
 * and the removed "content-padding" prop.
 */

const { createReporter, findAttribute, findBoundAttribute, spellings } = require('./helper');

const AI_BADGE_MESSAGE = 'The "ai-badge" prop is deprecated. Please use the AI badge directly in the slot.';
const CONTENT_PADDING_MESSAGE = 'The "content-padding" prop was removed.';

/**
 * Removes the "ai-badge" attribute and adds `badge` to a new "title" slot after the start tag.
 */
function moveAiBadgeToTitleSlot(node, aiBadgeAttribute, badge) {
    const indent = ' '.repeat(node.startTag.loc.start.column + 4);

    return (fixer) => [
        fixer.remove(aiBadgeAttribute),
        fixer.insertTextAfter(node.startTag, `\n${indent}<slot name="title">${badge}</slot>\n${indent}`),
    ];
}

/**
 * @param {RuleContext} context
 * @param {VElement} node
 */
function handleMtCard(context, node) {
    const report = createReporter(context, 'mt-card');

    // All reports of mt-card are on the element itself, so their order decides which fix wins
    const aiBadge = findAttribute(node, ...spellings('aiBadge'));
    if (aiBadge) {
        report(node, AI_BADGE_MESSAGE, moveAiBadgeToTitleSlot(node, aiBadge, '<sw-ai-copilot-badge />'));
    }

    const boundAiBadge = findBoundAttribute(node, ...spellings('aiBadge'));
    if (boundAiBadge) {
        report(node, AI_BADGE_MESSAGE, (fixer) => {
            // Without quotes, the expression fits into the v-if of the badge
            const condition = context
                .getSourceCode()
                .getText(boundAiBadge.value)
                .replace(/^['"]|['"]$/g, '');

            return moveAiBadgeToTitleSlot(node, boundAiBadge, `<sw-ai-copilot-badge v-if="${condition}" />`)(fixer);
        });
    }

    const contentPadding = findAttribute(node, ...spellings('contentPadding'));
    if (contentPadding) {
        report(node, CONTENT_PADDING_MESSAGE, (fixer) => fixer.remove(contentPadding));
    }

    const boundContentPadding = findBoundAttribute(node, ...spellings('contentPadding'));
    if (boundContentPadding) {
        report(node, CONTENT_PADDING_MESSAGE, (fixer) => fixer.remove(boundContentPadding));
    }
}

module.exports = { handleMtCard };
