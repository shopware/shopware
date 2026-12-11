/**
 * @sw-package framework
 */

const { inTemplate, testComponent } = require('./spec-helper');

testComponent('sw-entity-listing', {
    valid: [
        {
            name: '"sw-entity-listing" with data-source prop is allowed',
            code: inTemplate(`<sw-entity-listing
    :data-source="entityList"
    :repository="entityRepository"
    :columns="columns"
/>`),
        },
        {
            name: '"sw-entity-listing" without items prop is allowed',
            code: inTemplate(`<sw-entity-listing
    :repository="entityRepository"
    :columns="columns"
/>`),
        },
    ],
    invalid: [
        {
            name: '"sw-entity-listing" with deprecated items prop',
            code: inTemplate(`<sw-entity-listing
    :items="entityList"
    :repository="entityRepository"
    :columns="columns"
/>`),
            output: inTemplate(`<sw-entity-listing
    :data-source="entityList"
    :repository="entityRepository"
    :columns="columns"
/>`),
            errors: [
                '[sw-entity-listing] The "items" prop is deprecated and will be removed in v6.8.0. Please use "data-source" instead.',
            ],
            checkDisableFix: true,
        },
        {
            name: '"sw-entity-listing" with deprecated items prop [single line]',
            code: inTemplate('<sw-entity-listing :items="taxList" :repository="taxRepository" :columns="columns" />'),
            output: inTemplate(
                '<sw-entity-listing :data-source="taxList" :repository="taxRepository" :columns="columns" />',
            ),
            errors: [
                '[sw-entity-listing] The "items" prop is deprecated and will be removed in v6.8.0. Please use "data-source" instead.',
            ],
        },
        {
            name: '"sw-entity-listing" with deprecated items prop [multiple props]',
            code: inTemplate(`<sw-entity-listing
    ref="swSettingsTaxGrid"
    class="sw-settings-tax-list-grid"
    detail-route="sw.settings.tax.detail"
    :items="tax"
    :columns="getTaxColumns()"
    :repository="taxRepository"
    :full-page="false"
    :show-selection="false"
/>`),
            output: inTemplate(`<sw-entity-listing
    ref="swSettingsTaxGrid"
    class="sw-settings-tax-list-grid"
    detail-route="sw.settings.tax.detail"
    :data-source="tax"
    :columns="getTaxColumns()"
    :repository="taxRepository"
    :full-page="false"
    :show-selection="false"
/>`),
            errors: [
                '[sw-entity-listing] The "items" prop is deprecated and will be removed in v6.8.0. Please use "data-source" instead.',
            ],
        },
    ],
});
