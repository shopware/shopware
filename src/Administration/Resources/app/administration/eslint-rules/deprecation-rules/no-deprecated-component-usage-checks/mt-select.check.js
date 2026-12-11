/**
 * @sw-package framework
 *
 * Checks `mt-select` for the props, events and slots of the old `sw-select-field` that are deprecated.
 * The "default" and "label" slots can't be migrated automatically, so the fix only adds a reminder comment.
 */

const { createReporter, findSlotElement, reportDeprecations } = require('./helper');

const DEPRECATIONS = {
    props: [
        { name: 'value', renameTo: 'model-value', message: 'The "value" prop is deprecated. Use "model-value" instead.' },
        { name: 'aside', message: 'The "aside" prop was removed without a replacement.' },
    ],
    vModelValue: 'The "v-model:value" binding is deprecated. Use "v-model" instead.',
};

const DEFAULT_SLOT_TODO = 'Remove the "default" slot and use the "options" prop instead';
const LABEL_SLOT_TODO = 'Remove the "label" slot and use the "label" prop instead';

/**
 * Whether the reminder comment of an earlier fix run is already inside the element.
 */
function hasTodoComment(context, node, todo) {
    return context.getSourceCode().ast?.templateBody?.comments?.some((comment) => {
        return (
            comment.value.includes(todo) &&
            comment.loc.start.line >= node.loc.start.line &&
            comment.loc.end.line <= node.loc.end.line
        );
    });
}

/**
 * Finds the `update:value` listener written with the given directive name, `@` or `on` (for `v-on:`).
 */
function findUpdateValueListener(node, rawDirectiveName) {
    return node.startTag.attributes.find((attr) => {
        return (
            attr?.key?.type === 'VDirectiveKey' &&
            attr?.key?.name?.rawName === rawDirectiveName &&
            attr?.key?.argument?.name === 'update:value'
        );
    });
}

/**
 * @param {RuleContext} context
 * @param {VElement} node
 */
function handleMtSelect(context, node) {
    const report = createReporter(context, 'mt-select');
    const addTodoBefore = (element, todo) => (fixer) => {
        return fixer.insertTextBefore(element.startTag, `<!-- TODO Codemod: ${todo} -->\n`);
    };

    reportDeprecations(report, node, DEPRECATIONS);

    if (!hasTodoComment(context, node, DEFAULT_SLOT_TODO)) {
        const defaultSlotMessage = 'The "default" slot is deprecated. Use the "options" prop instead.';
        const childWithoutSlot = node.children.find((child) => child.type === 'VElement' && child.name !== 'template');
        const defaultSlot = findSlotElement(node, 'default');

        if (childWithoutSlot) {
            report(childWithoutSlot, defaultSlotMessage, addTodoBefore(childWithoutSlot, DEFAULT_SLOT_TODO));
        }

        if (defaultSlot) {
            report(defaultSlot, defaultSlotMessage, addTodoBefore(defaultSlot, DEFAULT_SLOT_TODO));
        }
    }

    const labelSlot = findSlotElement(node, 'label');
    if (labelSlot && !hasTodoComment(context, node, LABEL_SLOT_TODO)) {
        report(
            labelSlot,
            'The "label" slot is deprecated. Use the "label" prop instead.',
            addTodoBefore(labelSlot, LABEL_SLOT_TODO),
        );
    }

    const updateValueMessage = 'The "update:value" event is deprecated. Use "update:mode-value" instead.';
    const shortListener = findUpdateValueListener(node, '@');
    if (shortListener) {
        report(shortListener, updateValueMessage, (fixer) => fixer.replaceText(shortListener.key, '@update:model-value'));
    }

    const longListener = findUpdateValueListener(node, 'on');
    if (longListener) {
        report(longListener, updateValueMessage, (fixer) => fixer.replaceText(longListener.key, 'v-on:update:model-value'));
    }
}

module.exports = { handleMtSelect };
