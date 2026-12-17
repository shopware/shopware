/**
 * @sw-package framework
 *
 * The hand-written tables of the 6.8 codemods against the public API data of the Administration. Every block and
 * every member a table names for a component must be something the next major removes or changes in the model:
 * gone with the major flag on, or marked `@deprecated` for it. Then `check --target` warns about it too, without
 * the codemod. A name the model does not know as changed is a marker the core lacks, and stands on
 * `KNOWN_MARKER_GAPS` until the owning team adds the marker. The list can only shrink.
 */

const fs = require('fs');
const path = require('path');
const { lookupDataOf } = require('../../scripts/generate-public-api/lookup-data/lookup-data');
const { generateCurrentSnapshot } = require('../../scripts/generate-public-api/snapshot/committed-snapshot');

/**
 * Names the core changes in 6.8 without a marker or a feature flag that the model reads, and names the model does
 * not know in the component at all. Each one goes to the owning team as an issue.
 */
const KNOWN_MARKER_GAPS = [
    'no-custom-field-set-loaders.data.js: sw-bulk-edit-order/member:customFieldSetRepository',
    'no-custom-field-set-loaders.data.js: sw-bulk-edit-order/member:customFieldSetCriteria',
    'no-product-advanced-mode.data.js: sw-product-detail/member:showModeSetting',
    'no-product-advanced-mode.data.js: sw-product-detail-base/member:showModeSetting',
    'no-product-advanced-mode.data.js: sw-product-detail-specifications/member:showModeSetting',
    'no-product-advanced-mode.data.js: sw-product-deliverability-form/member:showModeSetting',
    'no-product-advanced-mode.data.js: sw-product-deliverability-downloadable-form/member:showModeSetting',
    'no-product-advanced-mode.data.js: sw-product-category-form/member:showModeSetting',
    'no-product-states.data.js: sw-product-list/member:productTypeOptions',
    'no-removed-twig-blocks.data.js: sw-order-detail-details/block:sw_order_detail_details_order_promotion',
    'no-removed-twig-blocks.data.js: sw-product-detail-context-prices/block:sw_product_detail_prices_price_empty_state_text',
    'no-removed-twig-blocks.data.js: sw-product-detail-context-prices/block:sw_product_detail_prices_price_empty_state_text_child',
    'no-removed-twig-blocks.data.js: sw-product-detail-context-prices/block:sw_product_detail_prices_price_empty_state_text_inherited',
    'no-removed-twig-blocks.data.js: sw-product-detail-context-prices/block:sw_product_detail_prices_price_empty_state_text_link',
    'no-removed-twig-blocks.data.js: sw-product-detail-context-prices/block:sw_product_detail_prices_price_empty_state_text_not_inherited',
    'no-removed-twig-blocks.data.js: sw-product-detail-context-prices/block:sw_product_detail_prices_price_empty_state_text_empty',
    'no-removed-twig-blocks.data.js: sw-product-detail-cross-selling/block:sw_product_detail_cross_selling_empty_state_icon',
    'no-removed-twig-blocks.data.js: sw-product-detail-cross-selling/block:sw_product_detail_cross_selling_empty_state_content',
    'no-removed-twig-blocks.data.js: sw-product-detail-cross-selling/block:sw_product_detail_cross_selling_empty_state_content_child',
    'no-removed-twig-blocks.data.js: sw-product-detail-cross-selling/block:sw_product_detail_cross_selling_empty_state_content_child_inherited',
    'no-removed-twig-blocks.data.js: sw-product-detail-cross-selling/block:sw_product_detail_cross_selling_empty_state_content_child_inherited_link',
    'no-removed-twig-blocks.data.js: sw-product-detail-cross-selling/block:sw_product_detail_cross_selling_empty_state_content_child_not_inherited',
    'no-removed-twig-blocks.data.js: sw-product-detail-cross-selling/block:sw_product_detail_cross_selling_empty_state_content_empty',
    'no-removed-twig-blocks.data.js: sw-product-packaging-form/block:sw_product_packaging_form_width_field',
    'no-removed-twig-blocks.data.js: sw-product-packaging-form/block:sw_product_packaging_form_height_field',
    'no-removed-twig-blocks.data.js: sw-product-packaging-form/block:sw_product_settings_form_length_field',
    'no-removed-twig-blocks.data.js: sw-product-packaging-form/block:sw_product_settings_form_weight_field',
    'no-removed-twig-blocks.data.js: sw-product-properties/block:sw_product_properties_filled_state_body_empty_state_image',
    'no-removed-twig-blocks.data.js: sw-product-properties/block:sw_product_properties_empty_state_image',
    'no-removed-twig-blocks.data.js: sw-property-search/block:sw_property_search_empty_image',
    'no-removed-twig-blocks.data.js: sw-settings-product-feature-sets-values-card/block:sw_product_feature_set_card_empty_state_label',
    'no-removed-twig-blocks.data.js: sw-tax-rule-card/block:sw_tax_rule_card_empty_state_label',
];

/** Components of the Storefront bundle, whose Administration sources the model does not read. */
const OUTSIDE_THE_MODEL = [
    'sw-settings-storefront-index',
    'sw-theme-manager-detail',
];

/** Every block and member a table names for a component, as `<table>: <component>/<kind>:<name>`. */
function tableEntries() {
    const memberTables = fs
        .readdirSync(__dirname)
        .filter((file) => file.endsWith('.data.js'))
        .flatMap((file) =>
            (require(path.join(__dirname, file)).members ?? [])
                .filter((member) => member.component)
                .flatMap((member) =>
                    [member.component].flat().map((component) => ({ table: file, component, kind: 'member', name: member.name })),
                ),
        );
    const removedBlocks = require('./no-removed-twig-blocks.data').groups.flatMap(({ component, blocks }) =>
        Object.keys(blocks).map((name) => ({ table: 'no-removed-twig-blocks.data.js', component, kind: 'block', name })),
    );
    const renamedBlocks = require('./no-renamed-twig-blocks.data').map(({ component, from }) => ({
        table: 'no-renamed-twig-blocks.data.js',
        component,
        kind: 'block',
        name: from,
    }));

    return [...memberTables, ...removedBlocks, ...renamedBlocks];
}

function keyOf({ table, component, kind, name }) {
    return `${table}: ${component}/${kind}:${name}`;
}

/** Whether the data knows that the next major removes or changes the entry, or the whole component. */
function isChanged(data, { component, kind, name }) {
    const unit = Object.hasOwn(data.units, `component:${component}`) ? data.units[`component:${component}`] : null;

    if (unit === null) {
        return false;
    }

    const elements = Object.hasOwn(unit.elements, name) ? unit.elements[name] : [];
    const matching = elements.filter((element) => (kind === 'block') === (element.kind === 'block'));

    return unit.inTarget.length > 0 || matching.some((element) => element.inTarget.length > 0);
}

describe('eslint-rules/deprecation-rules upgrade data against the model', () => {
    let entries;
    let units;

    beforeAll(() => {
        const data = lookupDataOf(generateCurrentSnapshot().model);

        entries = [...new Map(tableEntries().map((entry) => [keyOf(entry), entry])).values()]
            .filter(({ component }) => !OUTSIDE_THE_MODEL.includes(component))
            .map((entry) => ({ key: keyOf(entry), changed: isChanged(data, entry) }));
        units = data.units;
    });

    /** @characterization */
    it('reads none of the components it lists as outside of the model', () => {
        expect(OUTSIDE_THE_MODEL.filter((component) => Object.hasOwn(units, `component:${component}`))).toEqual([]);
    });

    /** @characterization */
    it('finds every name of the tables changed by the next major, apart from the known marker gaps', () => {
        expect(entries.filter(({ key, changed }) => !changed && !KNOWN_MARKER_GAPS.includes(key)).map(({ key }) => key)).toEqual([]);
    });

    /** @characterization */
    it('lists no marker gap that the model already knows as changed', () => {
        const closed = entries.filter(({ key, changed }) => changed && KNOWN_MARKER_GAPS.includes(key)).map(({ key }) => key);
        const unknown = KNOWN_MARKER_GAPS.filter((gap) => !entries.some(({ key }) => key === gap));

        expect([...closed, ...unknown]).toEqual([]);
    });
});
