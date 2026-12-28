/**
 * @sw-package framework
 */

const { RuleTester } = require('eslint');
const rule = require('./no-sw-radio-field-usage');

const ruleTester = new RuleTester({
    languageOptions: {
        parser: require('vue-eslint-parser'),
        ecmaVersion: 2021,
    },
});

const TODO =
    '<!-- TODO Codemod: Converted from sw-radio-field - please check if everything works correctly. option.description and option.helpText are not rendered, use mt-radio-group-card-item and its description prop for them -->';
const CARD_TODO =
    '<!-- TODO Codemod: Converted from sw-radio-field - please check if everything works correctly. option.helpText is not rendered -->';
const MIGRATE_MESSAGE =
    '"sw-radio-field" is deprecated and will be removed in 6.9. Please use "mt-radio-group-root" instead.';

const REPEATED = 'it is rendered in a loop or a scoped slot, where the ids of its items would repeat';

function manualMessage(reasons) {
    return `"sw-radio-field" is deprecated and will be removed in 6.9. It can't be converted to "mt-radio-group-root" automatically, because ${reasons}. Please migrate it manually.`;
}

ruleTester.run('no-sw-radio-field-usage', rule, {
    valid: [
        {
            name: 'allows empty files',
            filename: 'test.html.twig',
            code: '',
        },
        {
            name: 'allows mt-radio-group-root',
            filename: 'test.html.twig',
            code: `
<template>
    <mt-radio-group-root v-model="value" />
</template>`,
        },
    ],
    invalid: [
        {
            name: 'converts a field to plain items, whose TODO names the option fields they do not render',
            filename: 'sw-foo.html.twig',
            code: `
<template>
    <sw-radio-field
        v-model:value="selected"
        :options="options"
    />
</template>`,
            output: `
<template>
    ${TODO}
    <mt-radio-group-root v-model="selected">
        <mt-radio-group-list>
            <mt-radio-group-item
                v-for="(option, index) in options"
                :id="\`sw-foo__radio-1-\${index}\`"
                :key="index"
                :value="option.value"
                :label="option.name"
                :disabled="option.disabled"
            />
        </mt-radio-group-list>
    </mt-radio-group-root>
</template>`,
            errors: [{ message: MIGRATE_MESSAGE }],
        },
        {
            name: 'maps value, update event and description, drops identification and keeps the other attributes',
            filename: 'sw-foo.html.twig',
            code: `
<template>
    <div>
        <sw-radio-field
            v-if="isVisible"
            class="sw-foo__radio"
            identification="foo"
            :label="$t('sw-foo.label')"
            :value="selected"
            :options="getOptions()"
            :description="$t('sw-foo.description')"
            @update:value="onSelect"
        ></sw-radio-field>
    </div>
</template>`,
            output: `
<template>
    <div>
        ${TODO}
        <mt-radio-group-root
            v-if="isVisible"
            class="sw-foo__radio"
            :label="$t('sw-foo.label')"
            :model-value="selected"
            :hint="$t('sw-foo.description')"
            @update:model-value="onSelect"
        >
            <mt-radio-group-list>
                <mt-radio-group-item
                    v-for="(option, index) in getOptions()"
                    :id="\`sw-foo__radio-1-\${index}\`"
                    :key="index"
                    :value="option.value"
                    :label="option.name"
                    :disabled="option.disabled"
                />
            </mt-radio-group-list>
        </mt-radio-group-root>
    </div>
</template>`,
            errors: [{ message: MIGRATE_MESSAGE }],
        },
        {
            name: 'expands same-name shorthand bindings of the renamed props',
            filename: 'sw-foo.html.twig',
            code: `
<template>
    <sw-radio-field :value :options :description />
</template>`,
            output: `
<template>
    ${TODO}
    <mt-radio-group-root
        :model-value="value"
        :hint="description"
    >
        <mt-radio-group-list>
            <mt-radio-group-item
                v-for="(option, index) in options"
                :id="\`sw-foo__radio-1-\${index}\`"
                :key="index"
                :value="option.value"
                :label="option.name"
                :disabled="option.disabled"
            />
        </mt-radio-group-list>
    </mt-radio-group-root>
</template>`,
            errors: [{ message: MIGRATE_MESSAGE }],
        },
        {
            name: 'keeps the single quotes of an options binding that contains double quotes',
            filename: 'sw-foo.html.twig',
            code: `
<template>
    <sw-radio-field v-model:value="selected" :options='[{ value: "a", name: "A" }]' />
</template>`,
            output: `
<template>
    ${TODO}
    <mt-radio-group-root v-model="selected">
        <mt-radio-group-list>
            <mt-radio-group-item
                v-for='(option, index) in [{ value: "a", name: "A" }]'
                :id="\`sw-foo__radio-1-\${index}\`"
                :key="index"
                :value="option.value"
                :label="option.name"
                :disabled="option.disabled"
            />
        </mt-radio-group-list>
    </mt-radio-group-root>
</template>`,
            errors: [{ message: MIGRATE_MESSAGE }],
        },
        {
            name: 'renders card items with descriptions for block fields',
            filename: 'sw-foo.vue',
            code: `
<template>
    <sw-radio-field v-model:value="selected" block :options="options" description="Pick one" />
</template>`,
            output: `
<template>
    ${CARD_TODO}
    <mt-radio-group-root
        v-model="selected"
        hint="Pick one"
    >
        <mt-radio-group-list>
            <mt-radio-group-card-item
                v-for="(option, index) in options"
                :id="\`sw-foo__radio-1-\${index}\`"
                :key="index"
                :value="option.value"
                :label="option.name"
                :disabled="option.disabled"
                :description="option.description"
            />
        </mt-radio-group-list>
    </mt-radio-group-root>
</template>`,
            errors: [{ message: MIGRATE_MESSAGE }],
        },
        {
            name: 'drops the props without an equivalent and names them in the TODO',
            filename: 'sw-foo.html.twig',
            code: `
<template>
    <sw-radio-field
        v-model:value="selected"
        bordered
        required
        :ai-badge="hasAiBadge"
        :is-invalid="isInvalid"
        :options="options"
    />
</template>`,
            output: `
<template>
    <!-- TODO Codemod: Converted from sw-radio-field - please check if everything works correctly. Removed props without replacement: bordered, required, aiBadge, isInvalid. option.description and option.helpText are not rendered, use mt-radio-group-card-item and its description prop for them -->
    <mt-radio-group-root v-model="selected">
        <mt-radio-group-list>
            <mt-radio-group-item
                v-for="(option, index) in options"
                :id="\`sw-foo__radio-1-\${index}\`"
                :key="index"
                :value="option.value"
                :label="option.name"
                :disabled="option.disabled"
            />
        </mt-radio-group-list>
    </mt-radio-group-root>
</template>`,
            errors: [{ message: MIGRATE_MESSAGE }],
        },
        {
            name: 'numbers the radio groups of a file, converted ones included',
            filename: 'sw-foo.html.twig',
            code: `
<template>
    <mt-radio-group-root v-model="first" />
    <sw-radio-field v-model:value="second" :options="options" />
</template>`,
            output: `
<template>
    <mt-radio-group-root v-model="first" />
    ${TODO}
    <mt-radio-group-root v-model="second">
        <mt-radio-group-list>
            <mt-radio-group-item
                v-for="(option, index) in options"
                :id="\`sw-foo__radio-2-\${index}\`"
                :key="index"
                :value="option.value"
                :label="option.name"
                :disabled="option.disabled"
            />
        </mt-radio-group-list>
    </mt-radio-group-root>
</template>`,
            errors: [{ message: MIGRATE_MESSAGE }],
        },
        {
            name: 'reports slot content without a fix',
            filename: 'test.html.twig',
            code: `
<template>
    <sw-radio-field v-model:value="selected" :options="options">
        <template #custom-field-1="{ checked }">
            <input :disabled="!checked">
        </template>
    </sw-radio-field>
</template>`,
            output: null,
            errors: [{ message: manualMessage('it passes slot content, which has no place in the new item components') }],
        },
        {
            name: 'reports dynamic bindings and missing options without a fix',
            filename: 'test.html.twig',
            code: `
<template>
    <sw-radio-field v-bind="radioProps" />
</template>`,
            output: null,
            errors: [
                {
                    message: manualMessage(
                        'dynamic bindings (v-bind="..." or :[...]) cannot be mapped to the new props and ' +
                            'it has no bound "options" to render the items from',
                    ),
                },
            ],
        },
        {
            name: 'reports a bound block prop without a fix',
            filename: 'test.html.twig',
            code: `
<template>
    <sw-radio-field v-model:value="selected" :block="isBlock" :options="options" />
</template>`,
            output: null,
            errors: [
                {
                    message: manualMessage(
                        'a bound "block" cannot pick between "mt-radio-group-item" and "mt-radio-group-card-item"',
                    ),
                },
            ],
        },
        ...[
            'is-inherited',
            ':is-inheritance-field="isInheritanceField"',
            'disable-inheritance-toggle',
            ':map-inheritance="inheritance"',
            '@inheritance-restore="onRestore"',
            '@inheritance-remove="onRemove"',
        ].map((attribute) => ({
            name: `reports the inheritance attribute ${attribute} without a fix`,
            filename: 'test.html.twig',
            code: `
<template>
    <sw-radio-field v-model:value="selected" ${attribute} :options="options" />
</template>`,
            output: null,
            errors: [
                {
                    message: manualMessage(
                        'it uses inheritance props or events, which "mt-radio-group-root" does not support',
                    ),
                },
            ],
        })),
        {
            name: 'reports a usage inside a loop without a fix',
            filename: 'test.html.twig',
            code: `
<template>
    <div v-for="row in rows" :key="row.id">
        <sw-radio-field v-model:value="row.selected" :options="options" />
    </div>
</template>`,
            output: null,
            errors: [{ message: manualMessage(REPEATED) }],
        },
        {
            name: 'reports a usage inside a data grid cell without a fix',
            filename: 'test.html.twig',
            code: `
<template>
    <sw-data-grid :data-source="rows" :columns="columns">
        <template #column-selection="{ item }">
            <sw-radio-field v-model:value="item.selected" :options="options" />
        </template>
    </sw-data-grid>
</template>`,
            output: null,
            errors: [{ message: manualMessage(REPEATED) }],
        },
    ],
});
