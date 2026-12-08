/**
 * @sw-package framework
 */

const { RuleTester } = require('eslint');
const rule = require('./no-sw-empty-state-usage');

const ruleTester = new RuleTester({
    languageOptions: {
        parser: require('vue-eslint-parser'),
        ecmaVersion: 2021,
    },
});

const TODO = '<!-- TODO Codemod: Converted from sw-empty-state - please check if everything works correctly -->';
const MIGRATE_MESSAGE = '"sw-empty-state" is deprecated and will be removed in 6.9. Please use "mt-empty-state" instead.';

function manualMessage(reason) {
    return `"sw-empty-state" is deprecated and will be removed in 6.9. It can't be converted to "mt-empty-state" automatically, because ${reason}. Please migrate it manually.`;
}

/** A usage the rule converts to `mt-empty-state`. */
const migrated = ({ filename = 'test.html.twig', ...test }) => ({
    ...test,
    filename,
    errors: [{ message: MIGRATE_MESSAGE }],
});

/** A usage the rule only reports, because of `reason`. */
const manual = ({ reason, ...test }) => ({
    ...test,
    filename: 'test.html.twig',
    output: null,
    errors: [{ message: manualMessage(reason) }],
});

ruleTester.run('no-sw-empty-state-usage', rule, {
    valid: [
        {
            name: 'allows empty files',
            filename: 'test.html.twig',
            code: '',
        },
        {
            name: 'allows mt-empty-state',
            filename: 'test.html.twig',
            code: `
<template>
    <mt-empty-state headline="Title" description="Description" icon="regular-products" />
</template>`,
        },
    ],
    invalid: [
        migrated({
            name: 'renames title and subline and adds the module icon fallback',
            code: `
<template>
    <sw-empty-state :title="$t('foo.title')" :subline="$t('foo.subline')" />
</template>`,
            output: `
<template>
    ${TODO}
    <mt-empty-state :headline="$t('foo.title')" :description="$t('foo.subline')" :icon="$route.meta.$module.icon" centered />
</template>`,
        }),
        migrated({
            name: 'adds the module description fallback without subline',
            code: `
<template>
    <sw-empty-state title="Title" icon="regular-products" />
</template>`,
            output: `
<template>
    ${TODO}
    <mt-empty-state headline="Title" icon="regular-products" :description="$t($route.meta.$module.description)" centered />
</template>`,
        }),
        migrated({
            name: 'keeps multi line attributes, removes layout props and renames the actions slot',
            code: `
<template>
    <sw-empty-state
        v-if="!items.length"
        :title="$t('foo.title')"
        subline="Static subline"
        icon="regular-products"
        :absolute="false"
        empty-module
    >
        <template #actions>
            <mt-button @click="onCreate">Create</mt-button>
        </template>
    </sw-empty-state>
</template>`,
            output: `
<template>
    <!-- TODO Codemod: Converted from sw-empty-state - please check if everything works correctly. Removed props without replacement: absolute, emptyModule -->
    <mt-empty-state
        v-if="!items.length"
        :headline="$t('foo.title')"
        description="Static subline"
        icon="regular-products"
        centered
    >
        <template #button>
            <mt-button @click="onCreate">Create</mt-button>
        </template>
    </mt-empty-state>
</template>`,
        }),
        migrated({
            name: 'renames the actions slot in v-slot syntax and keeps surrounding Twig blocks',
            code: `
<template>
    <sw-empty-state title="Title" icon="regular-products" subline="Subline">
        {% block my_plugin_empty_state_actions %}
        <template v-slot:actions>
            <mt-button />
        </template>
        {% endblock %}
    </sw-empty-state>
</template>`,
            output: `
<template>
    ${TODO}
    <mt-empty-state headline="Title" icon="regular-products" description="Subline" centered>
        {% block my_plugin_empty_state_actions %}
        <template v-slot:button>
            <mt-button />
        </template>
        {% endblock %}
    </mt-empty-state>
</template>`,
        }),
        migrated({
            name: 'renames every conditional actions slot template',
            code: `
<template>
    <sw-empty-state title="Title" icon="regular-products" subline="Subline">
        <template v-if="canCreate" #actions>
            <mt-button>Create</mt-button>
        </template>
        <template v-else #actions>
            <mt-button>Request</mt-button>
        </template>
    </sw-empty-state>
</template>`,
            output: `
<template>
    ${TODO}
    <mt-empty-state headline="Title" icon="regular-products" description="Subline" centered>
        <template v-if="canCreate" #button>
            <mt-button>Create</mt-button>
        </template>
        <template v-else #button>
            <mt-button>Request</mt-button>
        </template>
    </mt-empty-state>
</template>`,
        }),
        migrated({
            name: 'converts an icon slot with a single icon and unwraps the default slot text',
            code: `
<template>
    <sw-empty-state :title="title" icon="regular-products">
        <template #icon>
            <mt-icon name="regular-rocket" size="40px" />
        </template>
        <p>{{ $t('foo.description') }}</p>
    </sw-empty-state>
</template>`,
            output: `
<template>
    ${TODO}
    <mt-empty-state :headline="title" :description="$t('foo.description')" icon="regular-rocket" centered />
</template>`,
        }),
        migrated({
            name: 'converts a bound icon name and an empty default slot',
            code: `
<template>
    <sw-empty-state :title="title" subline="Ignored">
        <template #icon><sw-icon :name="iconName" /></template>
        <template #default></template>
    </sw-empty-state>
</template>`,
            output: `
<template>
    ${TODO}
    <mt-empty-state :headline="title" :icon="iconName" centered />
</template>`,
        }),
        migrated({
            name: 'moves default slot text into the description and keeps the remaining slots',
            code: `
<template>
    <sw-empty-state :title="title" icon="regular-products">
        {{ $t("foo.description") }}
        <template #actions>
            <mt-button />
        </template>
    </sw-empty-state>
</template>`,
            output: `
<template>
    ${TODO}
    <mt-empty-state :headline="title" icon="regular-products" :description='$t("foo.description")' centered>
        <template #button>
            <mt-button />
        </template>
    </mt-empty-state>
</template>`,
        }),
        migrated({
            name: 'combines mixed default slot content and a dynamic showDescription',
            code: `
<template>
    <sw-empty-state :title="title" icon="regular-products" :show-description="hasDescription">
        Found {{ count }} \`items\`
    </sw-empty-state>
</template>`,
            output: `
<template>
    ${TODO}
    <mt-empty-state :headline="title" icon="regular-products" :description="hasDescription ? \`Found \${count} \\\`items\\\`\` : ''" centered />
</template>`,
        }),
        migrated({
            name: 'wraps complex showDescription conditions',
            code: `
<template>
    <sw-empty-state title="Title" icon="regular-products" subline="Subline" :show-description="a || b" />
</template>`,
            output: `
<template>
    ${TODO}
    <mt-empty-state headline="Title" icon="regular-products" :description="(a || b) ? 'Subline' : ''" centered />
</template>`,
        }),
        migrated({
            name: 'notes the lost module fallbacks of bound subline and icon values',
            code: `
<template>
    <sw-empty-state :title="title" :subline="emptyHint" :icon="orderIcon" />
</template>`,
            output: `
<template>
    <!-- TODO Codemod: Converted from sw-empty-state - please check if everything works correctly. "description" no longer falls back to the module description if it is null or undefined. "icon" no longer falls back to the module icon if it is null or undefined -->
    <mt-empty-state :headline="title" :description="emptyHint" :icon="orderIcon" centered />
</template>`,
        }),
        migrated({
            name: 'does not note module fallbacks for bound values which always resolve to a value',
            code: `
<template>
    <sw-empty-state title="Title" :subline="filtered ? $tc('foo.filtered') : $t('foo.empty')" :icon="'regular-' + type" />
</template>`,
            output: `
<template>
    ${TODO}
    <mt-empty-state headline="Title" :description="filtered ? $tc('foo.filtered') : $t('foo.empty')" :icon="'regular-' + type" centered />
</template>`,
        }),
        migrated({
            name: 'does not note module fallbacks for a hidden description or the module icon itself',
            code: `
<template>
    <sw-empty-state title="Title" :subline="emptyHint" :show-description="false" :icon="$route.meta.$module.icon" />
</template>`,
            output: `
<template>
    ${TODO}
    <mt-empty-state headline="Title" :icon="$route.meta.$module.icon" description="" centered />
</template>`,
        }),
        migrated({
            name: 'passes an empty description for a disabled showDescription',
            code: `
<template>
    <sw-empty-state :title="title" icon="regular-products" :show-description="false" color="#fff"></sw-empty-state>
</template>`,
            output: `
<template>
    <!-- TODO Codemod: Converted from sw-empty-state - please check if everything works correctly. Removed props without replacement: color -->
    <mt-empty-state :headline="title" icon="regular-products" description="" centered />
</template>`,
        }),
        migrated({
            name: 'keeps an existing centered attribute',
            code: `
<template>
    <sw-empty-state title="Title" icon="regular-products" subline="Subline" centered />
</template>`,
            output: `
<template>
    ${TODO}
    <mt-empty-state headline="Title" icon="regular-products" description="Subline" centered />
</template>`,
        }),
        migrated({
            name: 'notes that a static HTML description is rendered as text',
            code: `
<template>
    <sw-empty-state title="Say &quot;hi&quot;" icon="regular-products" subline="<b>bold</b>" auto-height />
</template>`,
            output: `
<template>
    <!-- TODO Codemod: Converted from sw-empty-state - please check if everything works correctly. Removed props without replacement: autoHeight. The description is rendered as plain text, HTML is no longer supported -->
    <mt-empty-state headline="Say &quot;hi&quot;" icon="regular-products" description="<b>bold</b>" centered />
</template>`,
        }),
        manual({
            name: 'reports custom icon slot content without a fix',
            code: `
<template>
    <sw-empty-state title="Title">
        <template #icon>
            <img :src="assetFilter('my-plugin/empty-state.svg')" alt="">
        </template>
    </sw-empty-state>
</template>`,
            reason: 'the "icon" slot renders custom content, but "mt-empty-state" only supports the "icon" prop',
        }),
        manual({
            name: 'reports conditional icon slot templates without a fix',
            code: `
<template>
    <sw-empty-state title="Title">
        <template v-if="isActive" #icon><mt-icon name="regular-checkmark" /></template>
        <template v-else #icon><mt-icon name="regular-times" /></template>
    </sw-empty-state>
</template>`,
            reason: 'the "icon" slot template has directives like v-if, which cannot be mapped to the "icon" prop',
        }),
        manual({
            name: 'reports a conditional default slot template without a fix',
            code: `
<template>
    <sw-empty-state title="Title">
        <template v-if="hasText" #default>Text</template>
    </sw-empty-state>
</template>`,
            reason: 'the default slot template has directives like v-if, which cannot be mapped to the "description" prop',
        }),
        manual({
            name: 'reports markup in the default slot without a fix',
            code: `
<template>
    <sw-empty-state title="Title">
        <template #default>
            <div class="description">Rich <b>text</b></div>
        </template>
    </sw-empty-state>
</template>`,
            reason: 'the default slot renders markup, but "mt-empty-state" only supports a plain text "description"',
        }),
        manual({
            name: 'reports Twig blocks inside the default slot without a fix',
            code: `
<template>
    <sw-empty-state title="Title">
        <p>{% block my_plugin_description %}Text{% endblock %}</p>
    </sw-empty-state>
</template>`,
            reason: 'the default slot renders markup, but "mt-empty-state" only supports a plain text "description"',
        }),
        manual({
            name: 'reports Twig blocks inside the default slot template without a fix',
            code: `
<template>
    <sw-empty-state title="Title">
        <template #default>
            {% block my_plugin_description %}{{ description }}{% endblock %}
        </template>
    </sw-empty-state>
</template>`,
            reason: 'the default slot renders markup, but "mt-empty-state" only supports a plain text "description"',
        }),
        migrated({
            name: 'keeps empty Twig blocks inside the element',
            code: `
<template>
    <sw-empty-state title="Title" icon="regular-products" subline="Subline">
        {% block my_plugin_empty_state_content %}{% endblock %}
    </sw-empty-state>
</template>`,
            output: `
<template>
    ${TODO}
    <mt-empty-state headline="Title" icon="regular-products" description="Subline" centered>
        {% block my_plugin_empty_state_content %}{% endblock %}
    </mt-empty-state>
</template>`,
        }),
        manual({
            name: 'reports dynamic bindings without a fix',
            code: `
<template>
    <sw-empty-state title="Title" v-bind="emptyStateProps" />
</template>`,
            reason: 'dynamic bindings (v-bind="..." or :[...]) cannot be mapped to the new props',
        }),
        manual({
            name: 'reports dynamic slot names without a fix',
            code: `
<template>
    <sw-empty-state title="Title">
        <template #[slotName]>Content</template>
    </sw-empty-state>
</template>`,
            reason: 'dynamic slot names cannot be mapped to the new slots',
        }),
        manual({
            name: 'reports descriptions mixing both quote types without a fix',
            code: `
<template>
    <sw-empty-state title="Title" icon="regular-products">
        {{ $t("foo", { name: 'bar' }) }}
    </sw-empty-state>
</template>`,
            reason: 'the description expression mixes single and double quotes',
        }),
        migrated({
            name: 'parses mustaches in Vue files',
            filename: 'test.vue',
            code: `
<template>
    <sw-empty-state :title="title" icon="regular-products">
        Found {{ count }} items
    </sw-empty-state>
</template>`,
            output: `
<template>
    ${TODO}
    <mt-empty-state :headline="title" icon="regular-products" :description="\`Found \${count} items\`" centered />
</template>`,
        }),
    ],
});
