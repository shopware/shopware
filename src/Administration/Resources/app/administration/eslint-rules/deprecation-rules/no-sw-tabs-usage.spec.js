/**
 * @sw-package framework
 */

const { RuleTester } = require('eslint');
const rule = require('./no-sw-tabs-usage');

const ruleTester = new RuleTester({
    languageOptions: {
        parser: require('vue-eslint-parser'),
        ecmaVersion: 2021,
    },
});

const allowedTemplates = [
    {
        name: 'allows empty files',
        code: '',
    },
    {
        name: 'allows mt-tabs',
        code: `
<template>
    <mt-tabs />
</template>`,
    },
    {
        name: 'allows standalone sw-tabs-item extension points',
        code: `
<template>
    <sw-tabs-item />
</template>`,
    },
    {
        name: 'allows sw-tabs in v-else fallback after matching feature flag',
        code: `
<template>
    <template v-if="feature.isActive('v6.8.0.0')">
        <mt-tabs />
    </template>

    <template v-else>
        <sw-tabs />
    </template>
</template>`,
    },
    {
        name: 'allows nested sw-tabs in v-else fallback after matching feature flag',
        code: `
<template>
    <template v-if="feature.isActive('v6.8.0.0')">
        <mt-tabs />
    </template>

    <template v-else>
        <div>
            <sw-tabs />
        </div>
    </template>
</template>`,
    },
    {
        name: 'allows sw-tabs in negated feature flag branch',
        code: `
<template>
    <template v-if="!feature.isActive('v6.8.0.0')">
        <sw-tabs />
    </template>
</template>`,
    },
    {
        name: 'allows sw-tabs in negated feature flag branch with double-quoted flag and parentheses',
        code: `
<template>
    <template v-if='!((feature.isActive("v6.8.0.0")))'>
        <sw-tabs />
    </template>
</template>`,
    },
    {
        name: 'allows sw-tabs in v-else fallback with double-quoted flag and parentheses',
        code: `
<template>
    <template v-if='(feature.isActive("v6.8.0.0"))'>
        <mt-tabs />
    </template>

    <template v-else>
        <sw-tabs />
    </template>
</template>`,
    },
    {
        name: 'allows sw-tabs with v-else after matching v-else-if feature branch',
        code: `
<template>
    <template v-if="localeCount == 1">
        <mt-text-field />
    </template>

    <template v-else-if="feature.isActive('v6.8.0.0')">
        <mt-tabs />
    </template>

    <sw-tabs v-else />
</template>`,
    },
    {
        name: 'allows sw-tabs fallback when active branch combines a guard and the feature flag',
        code: `
<template>
    <template v-if="hasTabs && feature.isActive('v6.8.0.0')">
        <mt-tabs v-if="hasTabs" />
    </template>

    <template v-else>
        <sw-tabs v-if="hasTabs" />
    </template>
</template>`,
    },
];

const reportedTemplates = [
    {
        name: 'disallows bare sw-tabs',
        code: `
<template>
    <sw-tabs />
</template>`,
    },
    {
        name: 'disallows sw-tabs in active feature flag branch',
        code: `
<template>
    <template v-if="feature.isActive('v6.8.0.0')">
        <sw-tabs />
    </template>
</template>`,
    },
    {
        name: 'disallows sw-tabs fallback paired with another feature flag',
        code: `
<template>
    <template v-if="feature.isActive('FEATURE_NEXT_12345')">
        <mt-tabs />
    </template>

    <template v-else>
        <sw-tabs />
    </template>
</template>`,
    },
    {
        name: 'disallows v-else fallback after negated matching feature flag',
        code: `
<template>
    <template v-if="!feature.isActive('v6.8.0.0')">
        <mt-tabs />
    </template>

    <template v-else>
        <sw-tabs />
    </template>
</template>`,
    },
    {
        name: 'disallows sw-tabs in v-else-if branch',
        code: `
<template>
    <template v-if="feature.isActive('v6.8.0.0')">
        <mt-tabs />
    </template>

    <template v-else-if="someOtherCondition">
        <sw-tabs />
    </template>
</template>`,
    },
    {
        name: 'disallows sw-tabs in arbitrary condition',
        code: `
<template>
    <template v-if="someOtherCondition">
        <sw-tabs />
    </template>
</template>`,
    },
];

ruleTester.run('no-sw-tabs-usage', rule, {
    valid: allowedTemplates.map((testCase) => ({ ...testCase, filename: 'test.html.twig' })),
    invalid: reportedTemplates.map((testCase) => ({
        ...testCase,
        filename: 'test.html.twig',
        errors: [{ messageId: 'noSwTabsUsage' }],
    })),
});
