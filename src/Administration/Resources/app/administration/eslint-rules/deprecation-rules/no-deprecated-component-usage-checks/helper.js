/**
 * @sw-package framework
 *
 * Shared helpers of the per-component checks of the `no-deprecated-component-usage` rule:
 * find attributes and slots of an element, report a deprecation, and report the deprecations
 * that many components share from a small table (see `reportDeprecations`).
 */

/**
 * The spellings a prop can have in a template, e.g. `isInvalid`, `is-invalid` and `isinvalid`.
 *
 * @param {string} camelCaseName
 * @returns {string[]}
 */
function spellings(camelCaseName) {
    const kebabCaseName = camelCaseName.replace(/[A-Z]/g, (letter) => `-${letter.toLowerCase()}`);

    return [
        camelCaseName,
        kebabCaseName,
        camelCaseName.toLowerCase(),
    ];
}

/**
 * Finds a plain attribute like `size="small"` by one of its names.
 */
function findAttribute(node, ...names) {
    return node.startTag.attributes.find((attr) => names.includes(attr.key.name));
}

/**
 * Finds a directive with one of the given arguments, e.g. `v-model:value` is
 * `findDirective(node, 'model', 'value')` and `@update:value` is `findDirective(node, 'on', 'update:value')`.
 */
function findDirective(node, directiveName, ...argumentNames) {
    return node.startTag.attributes.find((attr) => {
        return attr.key.name?.name === directiveName && argumentNames.includes(attr.key.argument?.name);
    });
}

/**
 * Finds a bound attribute like `:size="mySize"` or `v-bind:size="mySize"` by one of its names.
 */
function findBoundAttribute(node, ...names) {
    return findDirective(node, 'bind', ...names);
}

/**
 * Finds the first attribute that sets the prop, plain (`items="..."`) or bound (`:items="..."`).
 */
function findPlainOrBoundAttribute(node, name) {
    return node.startTag.attributes.find((attr) => {
        return attr.directive ? attr.key.name.name === 'bind' && attr.key.argument?.name === name : attr.key.name === name;
    });
}

/**
 * Finds a `<template #name>` or `<template v-slot:name>` child of the element.
 */
function findSlotTemplate(node, slotName) {
    return node.children.find((child) => {
        return (
            child.type === 'VElement' &&
            child.name === 'template' &&
            child.startTag?.attributes.find((attr) => {
                return attr.key?.name?.name === 'slot' && attr.key?.argument?.name === slotName;
            })
        );
    });
}

/**
 * Finds a child element with `#name` or `v-slot:name`, which unlike `findSlotTemplate` doesn't have to be a `<template>`.
 */
function findSlotElement(node, slotName) {
    return node.children.find((child) => {
        return (
            child.type === 'VElement' &&
            child.startTag &&
            child.startTag.attributes.find((attr) => {
                return attr.key?.name?.name === 'slot' && attr.key?.argument?.name === slotName;
            })
        );
    });
}

/**
 * The text of a slot on one line, so the fixes can keep it in a comment.
 * Throws when the slot does not start with text.
 */
function slotText(slot) {
    return slot.children[0].value.replace(/\n/g, '').replace(/\s+/g, ' ');
}

/**
 * A `replaceWith` for slots that became a prop: the slot is replaced with a comment that keeps its text.
 */
function commentForSlotReplacedByProp(slotName, propName) {
    return (slot) => {
        return `<!-- Slot "${slotName}" was removed and should be replaced with "${propName}" prop. Previous value was: ${slotText(slot)} -->`;
    };
}

/**
 * Creates the report function of one component: `report(node, message, fix)`.
 * It prefixes the message with `[component-name]` and drops the fix for the 'disableFix' option.
 * `fix` is optional and returns one fix or a list of fixes.
 *
 * @param {RuleContext} context
 * @param {string} componentName
 */
function createReporter(context, componentName) {
    return (node, message, fix) => {
        context.report({
            node,
            message: `[${componentName}] ${message}`,
            fix: (fixer) => (fix && !context.options.includes('disableFix') ? fix(fixer) : null),
        });
    };
}

/**
 * Renames a plain attribute (`value` → `model-value`), the argument of a bound attribute
 * (`:value` → `:model-value`) or the event of a listener (`@update:value` → `@update:model-value`).
 */
function renameAttribute(attribute, newName) {
    return (fixer) => fixer.replaceText(attribute.directive ? attribute.key.argument : attribute.key, newName);
}

function removeAttribute(attribute) {
    return (fixer) => fixer.remove(attribute);
}

/**
 * Reports the deprecated usages that many components share. Every part of the table is optional:
 * - `props`: `{ name, message, renameTo?, reportOnly? }`, checked in plain and bound form and in every spelling.
 *   The fix renames the prop to `renameTo`, does nothing with `reportOnly` and removes the prop otherwise.
 * - `vModelValue`: the message for `v-model:value`, which is fixed to `v-model`.
 * - `events`: `{ name, message, renameTo? }` for listeners; the fix renames the event or removes the listener.
 * - `slots`: `{ name, message, replaceWith(slot) }`; the fix replaces the slot template with the returned text.
 *
 * Every report is on its own attribute or slot, and ESLint sorts reports by position,
 * so the order of this function only matters when several fixes throw.
 *
 * @param {Function} report from `createReporter`
 * @param {VElement} node
 * @param {{ props?: object[], vModelValue?: string, events?: object[], slots?: object[] }} deprecations
 */
function reportDeprecations(report, node, { props = [], vModelValue, events = [], slots = [] }) {
    props.forEach((prop) => {
        const names = spellings(prop.name);

        [
            findAttribute(node, ...names),
            findBoundAttribute(node, ...names),
        ].forEach((attribute) => {
            if (!attribute) {
                return;
            }

            if (prop.renameTo) {
                report(attribute, prop.message, renameAttribute(attribute, prop.renameTo));
            } else if (prop.reportOnly) {
                report(attribute, prop.message);
            } else {
                report(attribute, prop.message, removeAttribute(attribute));
            }
        });
    });

    const vModelValueAttribute = vModelValue && findDirective(node, 'model', 'value');
    if (vModelValueAttribute) {
        report(vModelValueAttribute, vModelValue, (fixer) => fixer.replaceText(vModelValueAttribute.key, 'v-model'));
    }

    events.forEach((event) => {
        const listener = findDirective(node, 'on', event.name);
        if (!listener) {
            return;
        }

        const fix = event.renameTo ? renameAttribute(listener, event.renameTo) : removeAttribute(listener);
        report(listener, event.message, fix);
    });

    slots.forEach((slot) => {
        const slotTemplate = findSlotTemplate(node, slot.name);
        if (slotTemplate) {
            report(slotTemplate, slot.message, (fixer) => fixer.replaceText(slotTemplate, slot.replaceWith(slotTemplate)));
        }
    });
}

module.exports = {
    spellings,
    findAttribute,
    findDirective,
    findBoundAttribute,
    findPlainOrBoundAttribute,
    findSlotTemplate,
    findSlotElement,
    slotText,
    commentForSlotReplacedByProp,
    createReporter,
    reportDeprecations,
};
