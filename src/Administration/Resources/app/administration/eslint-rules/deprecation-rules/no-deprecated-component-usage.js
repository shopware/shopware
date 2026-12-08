/**
 * @sw-package framework
 *
 * Checks migrated Meteor (`mt-*`) and deprecated `sw-*` components for removed or renamed
 * props, events, and slots, and autofixes them unless `disableFix` is passed.
 *
 * @type {import('eslint').Rule.RuleModule}
 */

const { quote, readContentExpression } = require('./utils/template-expressions');

const isBind = (attr) => attr.type === 'VAttribute' && attr.key?.name?.name === 'bind';
const propVariants = (name) => {
    const kebab = name.replace(/([a-z0-9])([A-Z])/g, '$1-$2').toLowerCase();
    return [...new Set([name, kebab, kebab.replace(/-/g, '')])];
};

function findAttr(node, names) {
    const set = Array.isArray(names) ? names : propVariants(names);
    const attrs = node.startTag.attributes;
    return {
        static: attrs.find((attr) => !attr.directive && set.includes(attr.key.name)),
        bound: attrs.find((attr) => isBind(attr) && set.includes(attr.key?.argument?.name)),
    };
}

const findVModel = (node, name) =>
    node.startTag.attributes.find((attr) => attr.key?.name?.name === 'model' && attr.key?.argument?.name === name);

const findEvent = (node, name) =>
    node.startTag.attributes.find((attr) => attr.key?.name?.name === 'on' && attr.key?.argument?.name === name);

const findSlot = (node, slotName, requireTemplate = true) =>
    node.children.find(
        (child) =>
            child.type === 'VElement' &&
            (!requireTemplate || child.name === 'template') &&
            child.startTag?.attributes.some(
                (attr) => attr.key?.name?.name === 'slot' && attr.key?.argument?.name === slotName,
            ),
    );

function report(context, target, message, fixFn) {
    const descriptor = { node: target, message };
    if (fixFn) {
        descriptor.fix = function* (fixer) {
            if (context.options.includes('disableFix')) return;
            yield* fixFn(fixer);
        };
    }
    context.report(descriptor);
}

function slotCommentFix(slot, text) {
    return function* (fixer) {
        const raw = slot.children[0].value;
        const normalized = raw.replace(/\n/g, '').replace(/\s+/g, ' ');
        yield fixer.replaceText(slot, text(normalized));
    };
}

function checkRenameProp(context, node, name, { from, to, message, reportOnNode, vModelMessage }) {
    const { static: staticAttr, bound: boundAttr } = findAttr(node, from);
    const vModelAttr = vModelMessage !== false ? findVModel(node, from) : null;

    if (staticAttr) {
        report(context, reportOnNode ? node : staticAttr, `[${name}] ${message}`, function* (fixer) {
            yield fixer.replaceText(staticAttr.key, to);
        });
    }
    if (vModelAttr) {
        const msg = typeof vModelMessage === 'string' ? vModelMessage : message;
        report(context, reportOnNode ? node : vModelAttr, `[${name}] ${msg}`, function* (fixer) {
            yield fixer.replaceText(vModelAttr.key, 'v-model');
        });
    }
    if (boundAttr) {
        report(context, reportOnNode ? node : boundAttr, `[${name}] ${message}`, function* (fixer) {
            yield fixer.replaceText(boundAttr.key.argument, to);
        });
    }
}

function checkRemoveProp(context, node, name, { from, message, staticOnly, reportOnNode }) {
    const { static: staticAttr, bound: boundAttr } = findAttr(node, from);
    for (const attr of staticOnly ? [staticAttr] : [staticAttr, boundAttr]) {
        if (!attr) continue;
        report(context, reportOnNode ? node : attr, `[${name}] ${message}`, function* (fixer) {
            yield fixer.remove(attr);
        });
    }
}

function checkEvent(context, node, name, { from, to, message }) {
    const attr = findEvent(node, from);
    if (!attr) return;
    report(context, attr, `[${name}] ${message}`, function* (fixer) {
        if (to) {
            yield fixer.replaceText(attr.key.argument, to);
        } else {
            yield fixer.remove(attr);
        }
    });
}

function checkSlot(context, node, name, { slot, message, comment }) {
    const el = findSlot(node, slot);
    if (!el) return;
    report(
        context,
        el,
        `[${name}] ${message}`,
        typeof comment === 'function'
            ? slotCommentFix(el, comment)
            : function* (fixer) {
                  yield fixer.replaceText(el, comment);
              },
    );
}

const VALUE_TO_MODEL = (vModelMessage) => ({
    from: 'value',
    to: 'model-value',
    message: 'The "value" prop is deprecated. Use "model-value" instead.',
    ...(vModelMessage ? { vModelMessage } : {}),
});

const UPDATE_VALUE_EVENT = {
    from: 'update:value',
    to: 'update:model-value',
    message: 'The "update:value" event is deprecated. Use "update:mode-value" instead.',
};

const LABEL_SLOT_PROP = {
    slot: 'label',
    message: 'The "label" slot is deprecated. Use the "label" prop instead.',
    comment: (val) =>
        `<!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was: ${val} -->`,
};

const MEDIUM_SIZE_CHECK = (context, node, name) => {
    const size = findAttr(node, 'size').static;
    if (size?.value?.value !== 'medium') return;
    report(context, size, `[${name}] The "size" prop value "medium" is deprecated. Use "default" instead.`, function* (fixer) {
        yield fixer.replaceText(size.value, '"default"');
    });
};

function handleMtBanner(context, node) {
    const name = 'mt-banner';
    const notif = findAttr(node, 'notificationIndex').static;
    if (notif) {
        report(context, notif, `[${name}] The "notificationIndex" prop is deprecated. Use "bannerIndex" instead.`, function* (fixer) {
            yield fixer.replaceText(notif.key, 'bannerIndex');
        });
    }
    const showIcon = findAttr(node, 'showIcon').static;
    if (showIcon) {
        report(context, showIcon, `[${name}] The "showIcon" prop is deprecated. Use "hideIcon" instead.`, function* (fixer) {
            if (!showIcon.value) {
                yield fixer.remove(showIcon);
            } else {
                yield fixer.replaceText(showIcon, `hide-icon="!(${showIcon.value.value})"`);
            }
        });
    }
    const deprecatedVariants = { warning: 'attention', error: 'critical', success: 'positive' };
    const variant = findAttr(node, 'variant').static;
    const oldVal = variant?.value?.value;
    if (variant && Object.hasOwn(deprecatedVariants, oldVal)) {
        const nextVal = deprecatedVariants[oldVal];
        report(
            context,
            variant,
            `[${name}] The value "${oldVal}" for prop "variant" is deprecated. Use "${nextVal}" instead.`,
            function* (fixer) {
                yield fixer.replaceText(variant.value, `"${nextVal}"`);
            },
        );
    }
}

function handleMtButton(context, node) {
    const { static: variantAttr, bound: variantBind } = findAttr(node, 'variant');
    if (!variantAttr && !variantBind) {
        report(context, node, '[mt-button] No variant defined. Please use the "secondary" prop instead.', function* (fixer) {
            yield fixer.insertTextAfterRange([node.startTag.range[0], node.startTag.range[1] - 1], ' variant="secondary"');
        });
    }

    const variantFixes = {
        ghost: {
            message: 'The "variant" prop with value "ghost" is deprecated. Please use the "primary" prop in combination with "ghost" prop instead.',
            value: '"primary"',
            addGhost: true,
        },
        danger: {
            message: 'The "variant" prop with value "danger" is deprecated. Please use the "critical" prop instead.',
            value: '"critical"',
        },
        'ghost-danger': {
            message: 'The "variant" prop with value "ghost-danger" is deprecated. Please use the "critical" prop in combination with "ghost" prop instead.',
            value: '"critical"',
            addGhost: true,
        },
        contrast: {
            message: 'The "variant" prop with value "contrast" is deprecated without replacement.',
            value: '"TODO-Codemod-Variant-Contrast-Was-Removed"',
        },
        context: {
            message: 'The "variant" prop with value "context" is deprecated without replacement.',
            value: '"TODO-Codemod-Variant-Context-Was-Removed"',
        },
    };
    const variantVal = variantAttr?.value?.value;
    const variantSpec = variantVal && Object.hasOwn(variantFixes, variantVal) ? variantFixes[variantVal] : null;
    if (variantSpec) {
        report(context, node, `[mt-button] ${variantSpec.message}`, function* (fixer) {
            if (variantSpec.addGhost) yield fixer.insertTextAfterRange(variantAttr.range, ' ghost');
            yield fixer.replaceTextRange(variantAttr.value.range, variantSpec.value);
        });
    }

    const routerLink = node.startTag.attributes.find((attr) =>
        isBind(attr) ? attr.key?.argument?.name === 'router-link' : attr.key.name === 'router-link',
    );
    if (routerLink) {
        report(context, node, '[mt-button] The "router-link" prop is deprecated without replacement.', function* (fixer) {
            const val = isBind(routerLink)
                ? context.sourceCode.text.slice(routerLink.value.range[0], routerLink.value.range[1]).slice(1, -1)
                : `'${routerLink.value.value}'`;
            yield fixer.replaceTextRange(routerLink.range, `@click="$router.push(${val})"`);
        });
    }
}

function handleMtCard(context, node) {
    const { static: aiStatic, bound: aiBound } = findAttr(node, 'aiBadge');
    const indent = ' '.repeat(node.startTag.loc.start.column + 4);
    for (const [attr, isExpression] of [
        [aiStatic, false],
        [aiBound, true],
    ]) {
        if (!attr) continue;
        report(
            context,
            node,
            '[mt-card] The "ai-badge" prop is deprecated. Please use the AI badge directly in the slot.',
            function* (fixer) {
                yield fixer.remove(attr);
                const cond = isExpression
                    ? ` v-if="${context.sourceCode.getText(attr.value).replace(/^['"]|['"]$/g, '')}"`
                    : '';
                yield fixer.insertTextAfter(
                    node.startTag,
                    `\n${indent}<slot name="title"><sw-ai-copilot-badge${cond} /></slot>\n${indent}`,
                );
            },
        );
    }
}

function handleMtIcon(context, node) {
    const hasSize = Boolean(findAttr(node, 'size').static || findAttr(node, 'size').bound);
    for (const [prop, px] of [
        ['small', '16px'],
        ['large', '32px'],
    ]) {
        const { static: staticAttr, bound: boundAttr } = findAttr(node, prop);
        for (const attr of [staticAttr, boundAttr]) {
            if (!attr) continue;
            report(
                context,
                node,
                `[mt-icon] The "${prop}" prop is deprecated. Please use the "size" prop with value "${px}" instead.`,
                function* (fixer) {
                    if (!hasSize) yield fixer.insertTextAfterRange(attr.range, `size="${px}"`);
                    yield fixer.removeRange(attr.range);
                },
            );
        }
    }
}

function handleMtSelect(context, node) {
    const comments = context.sourceCode.ast?.templateBody?.comments ?? [];
    const hasComment = (needle) =>
        comments.some(
            (c) => c.value.includes(needle) && c.loc.start.line >= node.loc.start.line && c.loc.end.line <= node.loc.end.line,
        );

    const childrenWithoutSlot = node.children.find((child) => child.type === 'VElement' && child.name !== 'template');
    const defaultSlot = findSlot(node, 'default', false);
    const labelSlot = findSlot(node, 'label', false);

    if (!hasComment('Remove the "default" slot and use the "options" prop instead')) {
        for (const target of [childrenWithoutSlot, defaultSlot]) {
            if (!target) continue;
            report(context, target, '[mt-select] The "default" slot is deprecated. Use the "options" prop instead.', function* (fixer) {
                yield fixer.insertTextBefore(
                    target.startTag,
                    '<!-- TODO Codemod: Remove the "default" slot and use the "options" prop instead -->\n',
                );
            });
        }
    }

    if (labelSlot && !hasComment('Remove the "label" slot and use the "label" prop instead')) {
        report(context, labelSlot, '[mt-select] The "label" slot is deprecated. Use the "label" prop instead.', function* (fixer) {
            yield fixer.insertTextBefore(
                labelSlot.startTag,
                '<!-- TODO Codemod: Remove the "label" slot and use the "label" prop instead -->\n',
            );
        });
    }

    for (const [rawName, replacement] of [
        ['@', '@update:model-value'],
        ['on', 'v-on:update:model-value'],
    ]) {
        const event = node.startTag.attributes.find(
            (attr) =>
                attr.key?.type === 'VDirectiveKey' &&
                attr.key.name?.rawName === rawName &&
                attr.key.argument?.name === 'update:value',
        );
        if (event) {
            report(
                context,
                event,
                '[mt-select] The "update:value" event is deprecated. Use "update:mode-value" instead.',
                function* (fixer) {
                    yield fixer.replaceText(event.key, replacement);
                },
            );
        }
    }
}

function handleMtTabs(context, node) {
    const hasItems = node.startTag.attributes.some((attr) => attr.key?.argument?.name === 'items');
    if (hasItems) return;

    const defaultSlot = findSlot(node, 'default', false);
    const childrenWithoutSlot = node.children.find((child) => child.type === 'VElement' && child.name !== 'template');

    const serializeTabs = (container) => {
        const items = container.children
            .filter((child) => child.type === 'VElement' && child.name === 'sw-tabs-item')
            .map((child) => {
                const { static: nameAttr } = findAttr(child, 'name');
                const { static: routeStatic, bound: routeBound } = findAttr(child, 'route');
                const rawText = child.children.find((c) => c.type === 'VText')?.value?.replace(/\n/g, '').trim() ?? '';
                let fallback = 'TODO: change this property';
                if (routeBound) {
                    fallback = context.sourceCode.text.slice(
                        routeBound.value.expression.range[0],
                        routeBound.value.expression.range[1],
                    );
                } else if (routeStatic) {
                    fallback = routeStatic.value.value;
                }
                const label = readContentExpression(context.sourceCode, child)?.code ?? quote(rawText);
                return `    {\n        'label': ${label},\n        'name': ${quote(nameAttr ? nameAttr.value.value : fallback)}\n    }`;
            });
        return items.length === 0 ? '[]' : `[\n${items.join(',\n')}\n]`;
    };

    const insertPos = node.startTag.range[0] + '<mt-tabs'.length;
    const msg = '[mt-tabs] The default slot usage in mt-tabs was removed and replaced with the property "items".';

    if (defaultSlot) {
        report(context, node, msg, function* (fixer) {
            yield fixer.insertTextAfterRange([insertPos, insertPos], ` :items="${serializeTabs(defaultSlot)}"`);
            yield fixer.insertTextBeforeRange(
                defaultSlot.startTag.range,
                '<!-- TODO Codemod: This slot is not used anymore. Please use the "items" property instead. -->\n',
            );
        });
    }
    if (childrenWithoutSlot) {
        report(context, node, msg, function* (fixer) {
            yield fixer.insertTextAfterRange([insertPos, insertPos], ` :items="${serializeTabs(node)}"`);
            yield fixer.insertTextBeforeRange(
                node.children[0].range,
                '<!-- TODO Codemod: This slot is not used anymore. Please use the "items" property instead. -->',
            );
        });
    }
}

const TEXT_FIELD_SPEC = {
    renameProps: [VALUE_TO_MODEL()],
    removeProps: [
        { from: 'isInvalid', message: 'The "isInvalid" prop is deprecated. Remove it.' },
        { from: 'aiBadge', message: 'The "aiBadge" prop is deprecated. Remove it.' },
    ],
    events: [
        UPDATE_VALUE_EVENT,
        { from: 'base-field-mounted', message: 'The "base-field-mounted" event is deprecated. Remove it.' },
    ],
    slots: [LABEL_SLOT_PROP],
    custom: MEDIUM_SIZE_CHECK,
};

const COMPONENT_RULES = {
    'mt-banner': {
        removeProps: [{ from: 'appearance', message: 'The "appearance" prop is deprecated. Remove it.', staticOnly: true }],
        slots: [
            {
                slot: 'actions',
                message: 'The "actions" slot is deprecated. Remove it.',
                comment: '<!-- Slot "actions" was removed and has no replacement. -->',
            },
        ],
        custom: handleMtBanner,
    },
    'mt-button': { custom: handleMtButton },
    'mt-card': {
        removeProps: [{ from: 'contentPadding', message: 'The "content-padding" prop was removed.', reportOnNode: true }],
        custom: handleMtCard,
    },
    'mt-checkbox': {
        renameProps: [
            {
                from: 'partlyChecked',
                to: 'partial',
                message: 'The "partlyChecked" prop is deprecated. Use "partial" instead.',
                vModelMessage: false,
            },
        ],
        removeProps: [
            { from: 'id', message: 'The "id" prop is deprecated. Remove it without replacement.' },
            { from: 'ghostValue', message: 'The "ghostValue" prop is deprecated. Remove it without replacement.' },
            { from: 'padded', message: 'The "padded" prop is deprecated. Remove it without replacement.' },
        ],
        events: [
            {
                from: 'update:value',
                to: 'update:modelValue',
                message: 'The "update:value" event is deprecated. Use "update:modelValue" instead.',
            },
        ],
        slots: [
            {
                slot: 'hint',
                message: 'The "hint" slot is deprecated. Use the "label" prop instead.',
                comment: (val) =>
                    `<!-- Slot "hint" was removed and should be replaced with "label" prop. Previous value was: ${val} -->`,
            },
        ],
        custom(context, node) {
            const { static: s, bound: b } = findAttr(node, 'value');
            for (const attr of [s, b]) {
                if (attr) report(context, attr, '[mt-checkbox] The "value" prop is deprecated. Use "v-model" instead.');
            }
        },
    },
    'mt-colorpicker': {
        renameProps: [VALUE_TO_MODEL()],
        events: [UPDATE_VALUE_EVENT],
        slots: [LABEL_SLOT_PROP],
    },
    'mt-datepicker': {
        renameProps: [VALUE_TO_MODEL('The "v-model:value" binding is deprecated. Use "v-model" instead.')],
        events: [UPDATE_VALUE_EVENT],
        slots: [LABEL_SLOT_PROP],
    },
    'mt-email-field': TEXT_FIELD_SPEC,
    'mt-floating-ui': {
        custom(context, node) {
            const { static: s, bound: b } = findAttr(node, 'isOpened');
            if (s || b) return;
            report(
                context,
                node,
                '[mt-floating-ui] The floating-ui is not opened by default. Please set the "isOpened" prop to "true" to maintain backward compatibility.',
                function* (fixer) {
                    const pos = node.startTag.range[0] + '<mt-floating-ui'.length;
                    yield fixer.insertTextAfterRange([pos, pos], ' :isOpened="true"');
                },
            );
        },
    },
    'mt-icon': { custom: handleMtIcon },
    'mt-number-field': {
        renameProps: [VALUE_TO_MODEL()],
        events: [UPDATE_VALUE_EVENT],
        slots: [LABEL_SLOT_PROP],
    },
    'mt-password-field': {
        renameProps: [VALUE_TO_MODEL()],
        removeProps: [{ from: 'isInvalid', message: 'The "isInvalid" prop is deprecated. Remove it.' }],
        events: [
            UPDATE_VALUE_EVENT,
            { from: 'base-field-mounted', message: 'The "base-field-mounted" event is deprecated. Remove it.' },
        ],
        slots: [
            LABEL_SLOT_PROP,
            {
                slot: 'hint',
                message: 'The "hint" slot is deprecated. Use the "hint" prop instead.',
                comment: (val) =>
                    `<!-- Slot "hint" was removed and should be replaced with "hint" prop. Previous value was: ${val} -->`,
            },
        ],
        custom: MEDIUM_SIZE_CHECK,
    },
    'mt-progress-bar': {
        renameProps: [VALUE_TO_MODEL()],
        events: [UPDATE_VALUE_EVENT],
        custom(context, node) {
            const { static: s, bound: b } = findAttr(node, 'maxValue');
            if (s || b) return;
            report(
                context,
                node,
                '[mt-progress-bar] The "max-value" prop has no default anymore. Set it to 100 to keep the previous behavior.',
                function* (fixer) {
                    const attrs = node.startTag.attributes;
                    const pos =
                        attrs.length > 0
                            ? attrs[attrs.length - 1].range[1]
                            : node.startTag.range[0] + `<${node.rawName}`.length;
                    yield fixer.insertTextAfterRange([pos, pos], ' :max-value="100"');
                },
            );
        },
    },
    'mt-select': {
        renameProps: [VALUE_TO_MODEL('The "v-model:value" binding is deprecated. Use "v-model" instead.')],
        removeProps: [{ from: 'aside', message: 'The "aside" prop was removed without a replacement.' }],
        custom: handleMtSelect,
    },
    'mt-switch': {
        renameProps: [
            {
                from: 'noMarginTop',
                to: 'removeTopMargin',
                message: 'The "noMarginTop" prop is removed. Use "removeTopMargin" instead.',
                vModelMessage: false,
            },
            {
                from: 'value',
                to: 'model-value',
                message: 'The "value" prop is removed. Use "model-value" instead.',
                vModelMessage: 'The "value" prop is removed. Use "v-model" instead.',
            },
        ],
        removeProps: [
            { from: 'size', message: 'The "size" prop is removed with no replacement.' },
            { from: 'id', message: 'The "id" prop is removed with no replacement.' },
            { from: 'ghostValue', message: 'The "ghostValue" prop is removed.' },
            { from: 'padded', message: 'The "padded" prop is removed.' },
            { from: 'partlyChecked', message: 'The "partlyChecked" prop is removed.' },
        ],
        slots: [
            {
                slot: 'label',
                message: 'The "label" slot is removed. Use the "label" prop instead.',
                comment: (val) =>
                    `<!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was: ${val} -->`,
            },
            {
                slot: 'hint',
                message: 'The "hint" slot is removed with no replacement.',
                comment: '<!-- Slot "hint" was removed with no replacement. -->',
            },
        ],
    },
    'mt-tabs': {
        renameProps: [
            {
                from: 'isVertical',
                to: 'vertical',
                message: 'The property "isVertical" was renamed to "vertical".',
                reportOnNode: true,
                vModelMessage: false,
            },
        ],
        removeProps: [{ from: 'alignRight', message: 'The property "alignRight" was removed.', reportOnNode: true }],
        custom: handleMtTabs,
    },
    'mt-text-field': TEXT_FIELD_SPEC,
    'mt-textarea': {
        renameProps: [VALUE_TO_MODEL('The "v-model:value" binding is deprecated. Use "v-model" instead.')],
        events: [UPDATE_VALUE_EVENT],
        slots: [LABEL_SLOT_PROP],
    },
    'mt-url-field': {
        renameProps: [VALUE_TO_MODEL()],
        events: [UPDATE_VALUE_EVENT],
        slots: [
            LABEL_SLOT_PROP,
            {
                slot: 'hint',
                message: 'The "hint" slot is deprecated.',
                comment: (val) => `<!-- Slot "hint" was removed without replacement. Previous value was: ${val} -->`,
            },
        ],
    },
    'sw-entity-listing': {
        custom(context, node) {
            const attr = node.startTag.attributes.find((a) =>
                isBind(a) ? a.key?.argument?.name === 'items' : a.key.name === 'items',
            );
            if (!attr) return;
            report(
                context,
                attr,
                '[sw-entity-listing] The "items" prop is deprecated and will be removed in v6.8.0. Please use "data-source" instead.',
                function* (fixer) {
                    yield fixer.replaceTextRange(attr.key.range, isBind(attr) ? ':data-source' : 'data-source');
                },
            );
        },
    },
};

module.exports = {
    meta: {
        type: 'problem',
        fixable: 'code',
        docs: { description: 'No usage of deprecated components', recommended: true },
        schema: [{ enum: ['disableFix', 'enableFix'] }],
    },
    create(context) {
        return context.sourceCode.parserServices.defineTemplateBodyVisitor({
            VElement(node) {
                const spec = COMPONENT_RULES[node.name];
                if (!spec) return;
                for (const prop of spec.renameProps ?? []) checkRenameProp(context, node, node.name, prop);
                for (const prop of spec.removeProps ?? []) checkRemoveProp(context, node, node.name, prop);
                for (const event of spec.events ?? []) checkEvent(context, node, node.name, event);
                for (const slot of spec.slots ?? []) checkSlot(context, node, node.name, slot);
                if (spec.custom) spec.custom(context, node, node.name);
            },
        });
    },
};
