/**
 * @sw-package framework
 *
 * Migrates the deprecated `sw-radio-field` component to `mt-radio-group-root` with an item per option.
 *
 * `block` fields get `mt-radio-group-card-item`s, the others `mt-radio-group-item`s.
 * Usages without an automatic equivalent (slot content, dynamic bindings, unbound or missing `options`, bound
 * `block`, inheritance, usages in a loop or a scoped slot) are reported without a fix and stay `sw-radio-field` until
 * they are migrated manually.
 */

const OLD_COMPONENT = 'sw-radio-field';
const NEW_COMPONENT = 'mt-radio-group-root';
const INDENT = '    ';

// Props of sw-radio-field and sw-base-field without an equivalent in mt-radio-group-root, keyed by their normalized name
const REMOVED_PROPS = {
    bordered: 'bordered',
    required: 'required',
    aibadge: 'aiBadge',
    isinvalid: 'isInvalid',
};

const INHERITANCE_ATTRIBUTES = [
    'isinherited',
    'isinheritancefield',
    'disableinheritancetoggle',
    'mapinheritance',
    'inheritancerestore',
    'inheritanceremove',
];

const REASONS = {
    slotContent: 'it passes slot content, which has no place in the new item components',
    dynamicBinding: 'dynamic bindings (v-bind="..." or :[...]) cannot be mapped to the new props',
    options: 'it has no bound "options" to render the items from',
    block: 'a bound "block" cannot pick between "mt-radio-group-item" and "mt-radio-group-card-item"',
    inheritance: `it uses inheritance props or events, which "${NEW_COMPONENT}" does not support`,
    repeated: 'it is rendered in a loop or a scoped slot, where the ids of its items would repeat',
};

function normalizeName(name) {
    return name.replace(/-/g, '').toLowerCase();
}

function attributeName(attribute) {
    if (!attribute.directive) {
        return { directive: null, name: normalizeName(attribute.key.name) };
    }

    const argument = attribute.key.argument;

    return {
        directive: attribute.key.name.name,
        name: argument?.type === 'VIdentifier' ? normalizeName(argument.name) : null,
        dynamic: argument === null ? attribute.key.name.name === 'bind' : argument.type !== 'VIdentifier',
    };
}

function isRepeated(node) {
    for (let element = node; element?.type === 'VElement'; element = element.parent) {
        const repeats = element.startTag.attributes.some(
            (attribute) =>
                attribute.directive &&
                (attribute.key.name.name === 'for' || (attribute.key.name.name === 'slot' && attribute.value !== null)),
        );

        if (repeats) {
            return true;
        }
    }

    return false;
}

function idBase(filename) {
    return filename
        .split(/[\\/]/)
        .pop()
        .replace(/(\.html)?\.twig$|\.vue$|\.html$/, '');
}

/**
 * Sorts the attributes of the old tag into the root attributes, the options expression and the item type.
 * Returns `{ reasons }` if the usage can't be converted.
 */
function analyze(sourceCode, node) {
    const reasons = new Set();
    const rootAttributes = [];
    const removedProps = [];
    let options = null;
    let block = false;

    if (sourceCode.text.slice(node.startTag.range[1], node.endTag?.range[0] ?? node.startTag.range[1]).trim()) {
        reasons.add(REASONS.slotContent);
    }

    node.startTag.attributes.forEach((attribute) => {
        const text = sourceCode.getText(attribute);
        const { directive, name, dynamic } = attributeName(attribute);

        if (dynamic) {
            reasons.add(REASONS.dynamicBinding);
            return;
        }

        const keyText = sourceCode.getText(attribute.key);
        const valueText =
            directive === 'bind' && text === keyText ? `="${attribute.value.expression.name}"` : text.slice(keyText.length);

        if (name === 'options') {
            if (directive === 'bind' && attribute.value?.expression) {
                options = {
                    expression: sourceCode.getText(attribute.value.expression),
                    quote: sourceCode.text[attribute.value.range[0]] === "'" ? "'" : '"',
                };
            }
            return;
        }

        if (name === 'block') {
            if (directive) {
                reasons.add(REASONS.block);
            }
            block = true;
            return;
        }

        if (REMOVED_PROPS[name]) {
            removedProps.push(REMOVED_PROPS[name]);
            return;
        }

        if (INHERITANCE_ATTRIBUTES.includes(name)) {
            reasons.add(REASONS.inheritance);
            return;
        }

        if (name === 'identification') {
            return;
        }

        if (directive === 'model' && name === 'value') {
            rootAttributes.push(`v-model${valueText}`);
            return;
        }

        if (directive === 'bind' && name === 'value') {
            rootAttributes.push(`:model-value${valueText}`);
            return;
        }

        if (directive === 'on' && name === 'update:value') {
            rootAttributes.push(`@update:model-value${valueText}`);
            return;
        }

        if (name === 'description') {
            rootAttributes.push(`${directive === 'bind' ? ':' : ''}hint${valueText}`);
            return;
        }

        rootAttributes.push(text);
    });

    if (!options) {
        reasons.add(REASONS.options);
    }

    if (isRepeated(node)) {
        reasons.add(REASONS.repeated);
    }

    return { reasons: [...reasons], rootAttributes, removedProps, options, block };
}

function todoComment({ removedProps, block }) {
    let comment = `TODO Codemod: Converted from ${OLD_COMPONENT} - please check if everything works correctly`;

    if (removedProps.length > 0) {
        comment += `. Removed props without replacement: ${removedProps.join(', ')}`;
    }

    comment += block
        ? '. option.helpText is not rendered'
        : '. option.description and option.helpText are not rendered, use mt-radio-group-card-item and its description prop for them';

    return `<!-- ${comment} -->`;
}

function renderReplacement(migration, id, indentation) {
    const { rootAttributes, options, block } = migration;
    const item = block ? 'mt-radio-group-card-item' : 'mt-radio-group-item';
    const itemIndentation = `${indentation}${INDENT}${INDENT}`;
    const itemAttributes = [
        `v-for=${options.quote}(option, index) in ${options.expression}${options.quote}`,
        `:id="\`${id}-\${index}\`"`,
        ':key="index"',
        ':value="option.value"',
        ':label="option.name"',
        ':disabled="option.disabled"',
        ...(block ? [':description="option.description"'] : []),
    ];
    const rootOpening =
        rootAttributes.length > 1
            ? `<${NEW_COMPONENT}\n${rootAttributes.map((attribute) => `${indentation}${INDENT}${attribute}`).join('\n')}\n${indentation}>`
            : `<${[NEW_COMPONENT, ...rootAttributes].join(' ')}>`;

    return [
        todoComment(migration),
        `${indentation}${rootOpening}`,
        `${indentation}${INDENT}<mt-radio-group-list>`,
        `${itemIndentation}<${item}`,
        ...itemAttributes.map((attribute) => `${itemIndentation}${INDENT}${attribute}`),
        `${itemIndentation}/>`,
        `${indentation}${INDENT}</mt-radio-group-list>`,
        `${indentation}</${NEW_COMPONENT}>`,
    ].join('\n');
}

/**
 * @type {import('eslint').Rule.RuleModule}
 */
module.exports = {
    meta: {
        type: 'problem',
        fixable: 'code',
        docs: {
            description: `Migrate the deprecated "${OLD_COMPONENT}" to "${NEW_COMPONENT}"`,
            recommended: true,
        },
        messages: {
            migrate: `"${OLD_COMPONENT}" is deprecated and will be removed in 6.9. Please use "${NEW_COMPONENT}" instead.`,
            manual: `"${OLD_COMPONENT}" is deprecated and will be removed in 6.9. It can't be converted to "${NEW_COMPONENT}" automatically, because {{ reasons }}. Please migrate it manually.`,
        },
        schema: [],
    },

    /** @param {import('eslint').Rule.RuleContext} context */
    create(context) {
        const sourceCode = context.sourceCode;
        const base = idBase(context.filename);
        let radioGroups = 0;

        return sourceCode.parserServices.defineTemplateBodyVisitor({
            VElement(node) {
                if (node.name === NEW_COMPONENT) {
                    radioGroups += 1;
                    return;
                }

                if (node.name !== OLD_COMPONENT) {
                    return;
                }

                radioGroups += 1;
                const migration = analyze(sourceCode, node);

                if (migration.reasons.length > 0) {
                    context.report({
                        node: node.startTag,
                        messageId: 'manual',
                        data: { reasons: migration.reasons.join(' and ') },
                    });
                    return;
                }

                const id = `${base}__radio-${radioGroups}`;
                const indentation = ' '.repeat(node.loc.start.column);

                context.report({
                    node: node.startTag,
                    messageId: 'migrate',
                    fix: (fixer) => fixer.replaceText(node, renderReplacement(migration, id, indentation)),
                });
            },
        });
    },
};
