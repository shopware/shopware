/**
 * @sw-package framework
 *
 * Checks `mt-tabs` for the old `sw-tabs` usage: the `sw-tabs-item` children of the default slot become the
 * "items" prop, "isVertical" is renamed and "alignRight" is removed.
 */

const { quote, readContentExpression } = require('../utils/template-expressions');
const { createReporter, findAttribute, findBoundAttribute, findSlotElement, spellings } = require('./helper');

const SLOT_MESSAGE = 'The default slot usage in mt-tabs was removed and replaced with the property "items".';
const SLOT_TODO = '<!-- TODO Codemod: This slot is not used anymore. Please use the "items" property instead. -->';

/**
 * @param {Array<{ label: string, name: string }>} items JS source of each value
 * @returns {string}
 */
function serializeItems(items) {
    if (items.length === 0) {
        return '[]';
    }

    const entries = items.map((item) => `    {\n        'label': ${item.label},\n        'name': ${item.name}\n    }`);

    return `[\n${entries.join(',\n')}\n]`;
}

/**
 * Reads the "items" entry of a `sw-tabs-item`: its label from the text content and its name from the "name"
 * attribute, falling back to the "route".
 */
function readTabItem(context, tabItem) {
    const sourceCode = context.getSourceCode();
    const nameAttribute = findAttribute(tabItem, 'name');
    const name = nameAttribute ? nameAttribute.value.value : null;
    const text = tabItem.children
        .find((child) => child.type === 'VText')
        ?.value?.replace(/\n/g, '')
        .trim();

    // The route is read even when there is a name, so a bound route without an expression still throws
    const routeAttribute = findAttribute(tabItem, 'route');
    const boundRouteAttribute = findBoundAttribute(tabItem, 'route');
    let route = 'TODO: change this property';
    if (boundRouteAttribute) {
        route = sourceCode.text.slice(...boundRouteAttribute.value.expression.range);
    } else if (routeAttribute) {
        route = routeAttribute.value.value;
    }

    return {
        name: quote(name ?? route),
        // Keep $t(...) and $tc(...) labels as expressions, so the label is still translated
        label: readContentExpression(sourceCode, tabItem)?.code ?? quote(text ?? ''),
    };
}

/**
 * Adds the "items" prop built from the `sw-tabs-item` children of `slotElement` to the `mt-tabs` start tag.
 */
function addItemsProp(context, fixer, node, slotElement) {
    const tabItems = slotElement.children.filter((child) => child.type === 'VElement' && child.name === 'sw-tabs-item');
    const items = serializeItems(tabItems.map((tabItem) => readTabItem(context, tabItem)));
    const afterTagName = node.startTag?.range[0] + '<mt-tabs'.length;

    return fixer.insertTextAfterRange([afterTagName, afterTagName], ` :items="${items}"`);
}

/**
 * @param {RuleContext} context
 * @param {VElement} node
 */
function handleMtTabs(context, node) {
    const report = createReporter(context, 'mt-tabs');
    const hasItems = node.startTag.attributes.some((attr) => attr.key?.argument?.name === 'items');

    const defaultSlot = findSlotElement(node, 'default');
    if (defaultSlot && !hasItems) {
        report(node, SLOT_MESSAGE, (fixer) => [
            addItemsProp(context, fixer, node, defaultSlot),
            fixer.insertTextBeforeRange(defaultSlot.startTag.range, `${SLOT_TODO}\n`),
        ]);
    }

    const childWithoutSlot = node.children.find((child) => child.type === 'VElement' && child.name !== 'template');
    if (childWithoutSlot && !hasItems) {
        report(node, SLOT_MESSAGE, (fixer) => [
            addItemsProp(context, fixer, node, node),
            fixer.insertTextBeforeRange(node.children[0].range, SLOT_TODO),
        ]);
    }

    // All reports of mt-tabs are on the element itself, so their order decides which fix wins
    const isVertical = findAttribute(node, ...spellings('isVertical'));
    if (isVertical) {
        report(node, 'The property "isVertical" was renamed to "vertical".', (fixer) => {
            return fixer.replaceText(isVertical.key, 'vertical');
        });
    }

    const boundIsVertical = findBoundAttribute(node, ...spellings('isVertical'));
    if (boundIsVertical) {
        report(node, 'The property "isVertical" was renamed to "vertical".', (fixer) => {
            return fixer.replaceText(boundIsVertical.key.argument, 'vertical');
        });
    }

    const alignRight = findAttribute(node, ...spellings('alignRight'));
    if (alignRight) {
        report(node, 'The property "alignRight" was removed.', (fixer) => fixer.remove(alignRight));
    }

    const boundAlignRight = findBoundAttribute(node, ...spellings('alignRight'));
    if (boundAlignRight) {
        report(node, 'The property "alignRight" was removed.', (fixer) => fixer.remove(boundAlignRight));
    }
}

module.exports = { handleMtTabs };
