/**
 * @sw-package framework
 */

/** Name of the value binding an attribute of a Meteor field sets, or `null` for every other attribute.
 *  The parser lowercases names, so "modelValue" and "model-value" only differ in the dash.
 *
 *  @param {VAttribute | VDirective} attribute
 */
const getValueBinding = (attribute) => {
    if (!attribute.directive) {
        return attribute.key.name.replace('-', '') === 'modelvalue' ? 'model-value' : null;
    }

    const directive = attribute.key.name.name;
    const argument = attribute.key.argument?.name?.replace('-', '');

    if (directive === 'model' && !attribute.key.argument) return 'v-model';
    if (directive === 'bind' && argument === 'modelvalue') return 'model-value';
    if (directive === 'on' && argument === 'update:modelvalue') return 'update:model-value';

    return null;
};

/** Extensions that support 6.6 and 6.7 bind the old and the new name on one field. Once the old name is
 *  renamed, both bindings are the same: a listener runs twice and a `.vue` file does not compile.
 *
 *  @param {RuleContext} context
 *  @param {VElement} node
 */
const handleDuplicateBinding = (context, node) => {
    if (!node.name.startsWith('mt-')) {
        return;
    }

    const { text } = context.sourceCode;
    const getContent = (attribute) => {
        const modifiers = attribute.directive ? attribute.key.modifiers.map(({ name }) => name).sort() : [];
        const value = attribute.value ? text.slice(...attribute.value.range).replace(/^['"]|['"]$/g, '') : '';

        return [attribute.directive, ...modifiers, value.replace(/\s+/g, ' ').trim()].join('|');
    };
    const firstBindings = new Map();

    node.startTag.attributes.forEach((attribute) => {
        const binding = getValueBinding(attribute);

        if (!binding) return;

        if (!firstBindings.has(binding)) {
            firstBindings.set(binding, attribute);
            return;
        }

        if (getContent(firstBindings.get(binding)) !== getContent(attribute)) {
            context.report({
                node: attribute,
                message: `[${node.name}] "${binding}" is bound twice with different values. Keep the one the field should use.`,
            });
            return;
        }

        context.report({
            node: attribute,
            message: `[${node.name}] "${binding}" is bound twice. Remove the second binding.`,
            *fix(fixer) {
                if (context.options.includes('disableFix')) return;

                const textBefore = text.slice(0, attribute.range[0]);

                yield fixer.removeRange([textBefore.trimEnd().length, attribute.range[1]]);
            },
        });
    });
};

const duplicateBindingValidTests = [
    {
        name: 'A field with one value binding and one listener is allowed',
        filename: 'test.html.twig',
        code: `
            <template>
                <mt-text-field :model-value="name" @update:model-value="save" />
            </template>`,
    },
    {
        name: 'Two different "v-model" arguments are allowed',
        filename: 'test.html.twig',
        code: `
            <template>
                <mt-data-table v-model="selection" v-model:page="page" />
            </template>`,
    },
    {
        name: 'Both names on a component that is not converted are allowed',
        filename: 'test.html.twig',
        code: `
            <template>
                <sw-text-field v-model="name" v-model="name" />
            </template>`,
    },
];

const duplicateBindingInvalidTests = [
    {
        name: 'The old "v-model:value" next to "v-model" is renamed first [first pass]',
        filename: 'test.html.twig',
        code: `
            <template>
                <mt-text-field
                    v-model:value="name"
                    v-model="name"
                    label="Name"
                />
            </template>`,
        output: `
            <template>
                <mt-text-field
                    v-model="name"
                    v-model="name"
                    label="Name"
                />
            </template>`,
        errors: [{
            message: '[mt-text-field] The "value" prop is deprecated. Use "model-value" instead.',
        }],
    },
    {
        name: 'The second "v-model" is removed after the rename [second pass]',
        filename: 'test.html.twig',
        code: `
            <template>
                <mt-text-field
                    v-model="name"
                    v-model="name"
                    label="Name"
                />
            </template>`,
        output: `
            <template>
                <mt-text-field
                    v-model="name"
                    label="Name"
                />
            </template>`,
        errors: [{
            message: '[mt-text-field] "v-model" is bound twice. Remove the second binding.',
        }],
    },
    {
        name: 'Value and listener that are bound twice are kept once, in both spellings',
        filename: 'test.html.twig',
        code: `
            <template>
                <mt-checkbox :model-value="on" :modelValue="on" @update:modelValue="save" @update:model-value="save" />
            </template>`,
        output: `
            <template>
                <mt-checkbox :model-value="on" @update:modelValue="save" />
            </template>`,
        errors: [
            { message: '[mt-checkbox] "model-value" is bound twice. Remove the second binding.' },
            { message: '[mt-checkbox] "update:model-value" is bound twice. Remove the second binding.' },
        ],
    },
    {
        name: 'A binding that is there twice is only reported [disableFix]',
        filename: 'test.html.twig',
        options: ['disableFix'],
        code: `
            <template>
                <mt-switch v-model="active" v-model="active" />
            </template>`,
        errors: [{
            message: '[mt-switch] "v-model" is bound twice. Remove the second binding.',
        }],
    },
    {
        name: 'Two bindings with different values are reported and stay',
        filename: 'test.html.twig',
        code: `
            <template>
                <mt-select v-model="align" v-model="style" />
            </template>`,
        output: null,
        errors: [{
            message: '[mt-select] "v-model" is bound twice with different values. Keep the one the field should use.',
        }],
    },
    {
        name: 'Two bindings with different modifiers are reported and stay',
        filename: 'test.html.twig',
        code: `
            <template>
                <mt-text-field v-model.trim="name" v-model="name" />
            </template>`,
        output: null,
        errors: [{
            message: '[mt-text-field] "v-model" is bound twice with different values. Keep the one the field should use.',
        }],
    },
];

module.exports = {
    duplicateBindingValidTests,
    duplicateBindingInvalidTests,
    handleDuplicateBinding,
};
