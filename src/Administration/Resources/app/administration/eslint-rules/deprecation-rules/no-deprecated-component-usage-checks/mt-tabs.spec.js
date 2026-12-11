/**
 * @sw-package framework
 */

const { inTemplate, testComponent } = require('./spec-helper');

testComponent('mt-tabs', {
    valid: [
        {
            name: '"sw-tabs" usage is allowed',
            code: inTemplate('<sw-tabs />'),
        },
        {
            name: '"mt-tabs" keeps the "content" slot, which the mt-tabs wrapper renders',
            code: inTemplate(`<mt-tabs :items="items">
    <template #content="{ active }">
        The current active item is {{ active }}
    </template>
</mt-tabs>`),
        },
    ],
    invalid: [
        {
            name: '"mt-tabs" wrong "default" slot usage will be replaced with "items" property',
            code: inTemplate(`<mt-tabs>
    <template #default="{ active }">
        <sw-tabs-item name="tab1">Tab 1</sw-tabs-item>
        <sw-tabs-item name="tab2">Tab 2</sw-tabs-item>
    </template>
</mt-tabs>`),
            output: `
            <template>
                <mt-tabs :items="[
    {
        'label': 'Tab 1',
        'name': 'tab1'
    },
    {
        'label': 'Tab 2',
        'name': 'tab2'
    }
]">
                    <!-- TODO Codemod: This slot is not used anymore. Please use the "items" property instead. -->
<template #default="{ active }">
                        <sw-tabs-item name="tab1">Tab 1</sw-tabs-item>
                        <sw-tabs-item name="tab2">Tab 2</sw-tabs-item>
                    </template>
                </mt-tabs>
            </template>`,
            errors: ['[mt-tabs] The default slot usage in mt-tabs was removed and replaced with the property "items".'],
            checkDisableFix: true,
        },
        {
            name: '"mt-tabs" wrong "default" slot usage will be replaced with "items" property [with $tc snippet]',
            code: inTemplate(`<mt-tabs>
    <template #default="{ active }">
        <sw-tabs-item name="tab1">{{ $tc('sw-cms.elements.general.config.tab.one') }}</sw-tabs-item>
        <sw-tabs-item name="tab2">{{ $tc('sw-cms.elements.general.config.tab.two') }}</sw-tabs-item>
    </template>
</mt-tabs>`),
            output: `
            <template>
                <mt-tabs :items="[
    {
        'label': $tc('sw-cms.elements.general.config.tab.one'),
        'name': 'tab1'
    },
    {
        'label': $tc('sw-cms.elements.general.config.tab.two'),
        'name': 'tab2'
    }
]">
                    <!-- TODO Codemod: This slot is not used anymore. Please use the "items" property instead. -->
<template #default="{ active }">
                        <sw-tabs-item name="tab1">{{ $tc('sw-cms.elements.general.config.tab.one') }}</sw-tabs-item>
                        <sw-tabs-item name="tab2">{{ $tc('sw-cms.elements.general.config.tab.two') }}</sw-tabs-item>
                    </template>
                </mt-tabs>
            </template>`,
            errors: ['[mt-tabs] The default slot usage in mt-tabs was removed and replaced with the property "items".'],
            checkDisableFix: true,
        },
        {
            name: '"mt-tabs" wrong "default" slot usage will be replaced with "items" property [without direct slot declaration]',
            code: inTemplate(`<mt-tabs>
    <sw-tabs-item name="tab1">Tab 1</sw-tabs-item>
    <sw-tabs-item name="tab2">Tab 2</sw-tabs-item>
</mt-tabs>`),
            output: `
            <template>
                <mt-tabs :items="[
    {
        'label': 'Tab 1',
        'name': 'tab1'
    },
    {
        'label': 'Tab 2',
        'name': 'tab2'
    }
]"><!-- TODO Codemod: This slot is not used anymore. Please use the "items" property instead. -->
                    <sw-tabs-item name="tab1">Tab 1</sw-tabs-item>
                    <sw-tabs-item name="tab2">Tab 2</sw-tabs-item>
                </mt-tabs>
            </template>`,
            errors: ['[mt-tabs] The default slot usage in mt-tabs was removed and replaced with the property "items".'],
        },
        {
            name: '"mt-tabs" property "isVertical" was renamed to "vertical"',
            code: inTemplate('<mt-tabs is-vertical />'),
            output: inTemplate('<mt-tabs vertical />'),
            errors: ['[mt-tabs] The property "isVertical" was renamed to "vertical".'],
            checkDisableFix: true,
        },
        {
            name: '"mt-tabs" property "isVertical" was renamed to "vertical" [expression]',
            code: inTemplate('<mt-tabs :is-vertical="true" />'),
            output: inTemplate('<mt-tabs :vertical="true" />'),
            errors: ['[mt-tabs] The property "isVertical" was renamed to "vertical".'],
            checkDisableFix: true,
        },
        {
            name: '"mt-tabs" property "alignRight" was removed',
            code: inTemplate('<mt-tabs align-right />'),
            output: inTemplate('<mt-tabs  />'),
            errors: ['[mt-tabs] The property "alignRight" was removed.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-tabs" property "alignRight" was removed [expression]',
            code: inTemplate('<mt-tabs :align-right="true" />'),
            output: inTemplate('<mt-tabs  />'),
            errors: ['[mt-tabs] The property "alignRight" was removed.'],
            checkDisableFix: true,
        },
        {
            name: '"mt-tabs" handle complex scenario',
            code: inTemplate(`<mt-tabs
    v-if="productId"
    class="sw-product-detail-page__tabs"
    position-identifier="sw-product-detail"
>
    <sw-tabs-item
        class="sw-product-detail__tab-general"
        route="sw.product.detail.base"
        :has-error="swProductDetailBaseError"
        :title="$tc('sw-product.detail.tabGeneral')"
    >
        {{ $tc('sw-product.detail.tabGeneral') }}
    </sw-tabs-item>

    <sw-tabs-item
        class="sw-product-detail__tab-specifications"
        :route="{ name: 'sw.product.detail.specifications', params: { id: $route.params.id } }"
        :title="$tc('sw-product.detail.tabSpecifications')"
    >
        {{ $tc('sw-product.detail.tabSpecifications') }}
    </sw-tabs-item>
</mt-tabs>`),
            output: `
            <template>
                <mt-tabs :items="[
    {
        'label': $tc('sw-product.detail.tabGeneral'),
        'name': 'sw.product.detail.base'
    },
    {
        'label': $tc('sw-product.detail.tabSpecifications'),
        'name': '{ name: \\'sw.product.detail.specifications\\', params: { id: $route.params.id } }'
    }
]"
                    v-if="productId"
                    class="sw-product-detail-page__tabs"
                    position-identifier="sw-product-detail"
                ><!-- TODO Codemod: This slot is not used anymore. Please use the "items" property instead. -->
                    <sw-tabs-item
                        class="sw-product-detail__tab-general"
                        route="sw.product.detail.base"
                        :has-error="swProductDetailBaseError"
                        :title="$tc('sw-product.detail.tabGeneral')"
                    >
                        {{ $tc('sw-product.detail.tabGeneral') }}
                    </sw-tabs-item>

                    <sw-tabs-item
                        class="sw-product-detail__tab-specifications"
                        :route="{ name: 'sw.product.detail.specifications', params: { id: $route.params.id } }"
                        :title="$tc('sw-product.detail.tabSpecifications')"
                    >
                        {{ $tc('sw-product.detail.tabSpecifications') }}
                    </sw-tabs-item>
                </mt-tabs>
            </template>`,
            errors: ['[mt-tabs] The default slot usage in mt-tabs was removed and replaced with the property "items".'],
        },
        {
            name: '"mt-tabs" keeps double-quoted snippet labels as expressions in .vue files',
            filename: 'test.vue',
            code: inTemplate(`<mt-tabs>
    <sw-tabs-item name="tab1">{{ $t("sw-cms.tab.one") }}</sw-tabs-item>
</mt-tabs>`),
            output: `
            <template>
                <mt-tabs :items="[
    {
        'label': $t('sw-cms.tab.one'),
        'name': 'tab1'
    }
]"><!-- TODO Codemod: This slot is not used anymore. Please use the "items" property instead. -->
                    <sw-tabs-item name="tab1">{{ $t("sw-cms.tab.one") }}</sw-tabs-item>
                </mt-tabs>
            </template>`,
            errors: ['[mt-tabs] The default slot usage in mt-tabs was removed and replaced with the property "items".'],
        },
        {
            name: '"mt-tabs" escapes double quotes of text labels, so the items attribute stays valid',
            code: inTemplate(`<mt-tabs>
    <sw-tabs-item name="tab1">Tab "A"</sw-tabs-item>
    <sw-tabs-item name="tab2">Tab &quot;B&quot;</sw-tabs-item>
</mt-tabs>`),
            output: `
            <template>
                <mt-tabs :items="[
    {
        'label': 'Tab \\x22A\\x22',
        'name': 'tab1'
    },
    {
        'label': 'Tab \\x22B\\x22',
        'name': 'tab2'
    }
]"><!-- TODO Codemod: This slot is not used anymore. Please use the "items" property instead. -->
                    <sw-tabs-item name="tab1">Tab "A"</sw-tabs-item>
                    <sw-tabs-item name="tab2">Tab &quot;B&quot;</sw-tabs-item>
                </mt-tabs>
            </template>`,
            errors: ['[mt-tabs] The default slot usage in mt-tabs was removed and replaced with the property "items".'],
        },
    ],
});
