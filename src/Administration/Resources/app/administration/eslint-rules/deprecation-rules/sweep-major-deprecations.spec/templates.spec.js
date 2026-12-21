/**
 * @sw-package framework
 */

const { RuleTester } = require('eslint');
const vueParser = require('vue-eslint-parser');
const rule = require('../sweep-major-deprecations');

const options = [{ version: 'v6.8.0' }];
const marker = '{# @deprecated tag:v6.8.0 - The old tabs go. #}';

/**
 * A template file as the twig-vue processor hands it to the Vue parser, inside a block like a real one.
 */
function template(markup) {
    return `<template>\n{% block sw_example %}\n${markup}\n{% endblock %}\n</template>`;
}

/**
 * A case for the template `code` that the sweep turns into the template `output`.
 */
function swept(name, code, output, errors = [{ messageId: 'branch' }]) {
    return {
        name,
        options,
        filename: 'sw-example.html.twig',
        languageOptions: { parser: vueParser },
        code: template(code),
        output: output === null ? null : template(output),
        errors,
    };
}

new RuleTester().run('sweep-major-deprecations (templates)', rule, {
    valid: [
        {
            name: 'a branch of another major',
            options,
            filename: 'sw-example.html.twig',
            languageOptions: { parser: vueParser },
            code: template('<div v-if="!feature.isActive(\'v6.9.0.0\')"></div>'),
        },
        {
            name: 'an element marker without a removal wording',
            options,
            filename: 'sw-example.html.twig',
            languageOptions: { parser: vueParser },
            code: template(
                '{# @deprecated tag:v6.8.0 - `:rule-filter` binds `ruleFilterCriteria` instead. #}\n<sw-select :rule-filter="x" />',
            ),
        },
    ],

    invalid: [
        swept(
            'the old template first: it goes, the v-else template gives way to its content',
            `${marker}
<template v-if="!feature.isActive('v6.8.0.0')">
    <sw-tabs />
</template>
<template v-else>
    <mt-tabs />
    <span>new</span>
</template>`,
            `<mt-tabs />
<span>new</span>`,
        ),
        swept(
            'the new element first: it loses its v-if, the rest of the chain goes',
            `${marker}
<mt-tabs v-if="feature.isActive('v6.8.0.0')" />
<sw-tabs v-else-if="isOpen" />
{# The old tabs. #}
<sw-tabs v-else />`,
            '<mt-tabs />',
        ),
        swept(
            'a v-else-if after the old element takes over the chain',
            `${marker}
<sw-tabs v-if="!feature.isActive('v6.8.0.0')" />
<mt-tabs v-else-if="isOpen" />
<span v-else>closed</span>`,
            `<mt-tabs v-if="isOpen" />
<span v-else>closed</span>`,
        ),
        swept(
            'a v-else element with other attributes keeps them',
            `${marker}
<template v-if="!feature.isActive('v6.8.0.0')">old</template>
<template v-else #default>new</template>`,
            '<template #default>new</template>',
        ),
        swept(
            'an old element without a chain goes, with one of the blank lines around it',
            `<div>start</div>

${marker}
<sw-tabs v-if="!feature.isActive('v6.8.0.0')" />

<div>end</div>`,
            `<div>start</div>

<div>end</div>`,
        ),
        swept(
            'a v-show of the new element loses its condition',
            `${marker}\n<div v-show="feature.isActive('v6.8.0.0') || isOpen">new</div>`,
            '<div>new</div>',
        ),
        swept(
            'a v-show of the old element goes',
            `<div>start</div>\n${marker}\n<div v-show="!feature.isActive('v6.8.0.0')">old</div>`,
            '<div>start</div>',
        ),
        swept(
            'a ternary in a binding keeps the new side',
            `${marker}\n<sw-field :label="feature.isActive('v6.8.0.0') ? newLabel : oldLabel" />`,
            '<sw-field :label="newLabel" />',
        ),
        swept(
            'a v-if of the new element keeps the marker that names a binding to remove',
            `{# @deprecated tag:v6.8.0 - Remove \`:rule-filter\`. #}
<sw-select v-if="feature.isActive('v6.8.0.0')" :rule-filter="ruleFilterDeprecated" />`,
            `{# @deprecated tag:v6.8.0 - Remove \`:rule-filter\`. #}
<sw-select :rule-filter="ruleFilterDeprecated" />`,
        ),
        swept(
            'an element marker that names bindings and handlers to remove',
            `{# @deprecated tag:v6.8.0 - Remove \`:rule-filter\` and \`@loading-change\`, the defaults apply. #}
<sw-select
    v-model:rules="rules"
    :rule-filter="ruleFilterDeprecated"
    @loading-change="updateLoading"
/>`,
            `<sw-select
    v-model:rules="rules"
/>`,
            [{ messageId: 'binding', data: { version: 'v6.8.0', name: ':rule-filter`, `@loading-change' } }],
        ),
        swept(
            'an element marker that names a binding by its argument',
            '{# @deprecated tag:v6.8.0 - The `export-config` binding will be removed. #}\n<component :is="view" :export-config="config" />',
            '<component :is="view" />',
            [{ messageId: 'binding' }],
        ),
        swept(
            'an element marker that names the element itself',
            '<div>start</div>\n{# @deprecated tag:v6.8.0 - Remove `<sw-old-banner>`. #}\n<sw-old-banner />',
            '<div>start</div>',
            [{ messageId: 'binding' }],
        ),
        swept(
            'an element marker whose name matches nothing on the element',
            '{# @deprecated tag:v6.8.0 - Remove `:rule-filter`. #}\n<sw-select :rules="rules" />',
            null,
            [
                {
                    message:
                        'The marker names `:rule-filter`, which is no binding, handler or tag of this element. ' +
                        'Remove it by hand.',
                },
            ],
        ),
        swept(
            'a v-if that the flag leaves open stays',
            `${marker}\n<div v-if="hasTabs && feature.isActive('v6.8.0.0')"></div>`,
            null,
            [{ messageId: 'undetermined' }],
        ),
        swept(
            'a v-if chain that goes on behind a Twig tag stays',
            `${marker}
<sw-tabs v-if="!feature.isActive('v6.8.0.0')" />
{% endblock %}
{% block sw_example_new %}
<mt-tabs v-else />`,
            null,
            [{ messageId: 'tangled' }],
        ),
        swept(
            'a chain whose links hold Twig blocks inside them',
            `${marker}
<sw-tabs v-if="!feature.isActive('v6.8.0.0')" />
<template v-else-if="isOpen">
    {% block sw_example_open %}
    <mt-tabs />
    {% endblock %}
</template>
<span v-else>closed</span>`,
            `<template v-if="isOpen">
    {% block sw_example_open %}
    <mt-tabs />
    {% endblock %}
</template>
<span v-else>closed</span>`,
        ),
        swept(
            'a v-show of the old element that starts a v-if chain stays',
            `${marker}
<div v-if="isOpen" v-show="!feature.isActive('v6.8.0.0')">old</div>
<div v-else>closed</div>`,
            null,
            [{ messageId: 'tangled' }],
        ),
        swept(
            'an element marker that removes the start of a v-if chain stays',
            `{# @deprecated tag:v6.8.0 - Remove \`<sw-old-banner>\`. #}
<sw-old-banner v-if="isOpen" />
<div v-else>closed</div>`,
            null,
            [{ messageId: 'tangled' }],
        ),
        swept(
            'a flag bound to a prop stays',
            '<sw-button :disabled="!feature.isActive(\'v6.8.0.0\')" />',
            null,
            [{ messageId: 'flagAsValue' }],
        ),
        swept(
            'a flag in an interpolation stays',
            "<span>{{ feature.isActive('v6.8.0.0') ? newLabel : oldLabel }}</span>",
            null,
            [{ messageId: 'flagAsValue' }],
        ),
        swept(
            'a flag on a later link of a v-else-if chain stays',
            '<div v-if="isOpen"></div>\n<div v-else-if="feature.isActive(\'v6.8.0.0\')"></div>',
            null,
            [{ messageId: 'elseIfLink' }],
        ),
    ],
});
