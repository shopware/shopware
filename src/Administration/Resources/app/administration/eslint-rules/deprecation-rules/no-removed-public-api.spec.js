/**
 * @sw-package framework
 */

const fs = require('fs');
const os = require('os');
const path = require('path');
const { RuleTester } = require('eslint');
const rule = require('./no-removed-public-api');

const GONE = { rule: 'block_missing', text: 'The block is gone.', at: 'src/module/sw-order/page/sw-order-detail/sw-order-detail.html.twig:155' };
const REMOVED = { rule: 'deprecated_removal', text: 'The method carries @deprecated tag:v6.8.0, so it goes away with v6.8.0.' };

const element = (kind, inTarget = [], extra = {}) => ({ kind, existsNow: true, isPrivate: false, inTarget, ...extra });
const unit = (elements, extra = {}) => ({ isPrivate: false, existsNow: true, inTarget: [], elements, ...extra });

const DATA = {
    version: 1,
    majorFlag: 'v6.8.0.0',
    majorVersion: 'v6.8.0',
    units: {
        'component:sw-order-detail': unit({
            sw_order_detail_content_tabs_general: [element('block', [GONE])],
            sw_order_detail_content: [element('block')],
            sw_order_card_title: [element('block', [GONE])],
            sw_order_detail_line_items: [
                element('block', [{ rule: 'block_scope_missing', text: 'The block loses the variable item.', mentions: 'item' }]),
            ],
            onSave: [element('method', [REMOVED])],
            isLoading: [element('data')],
            showModeSetting: [element('computed', [{ rule: 'computed_missing', text: 'The computed is gone.' }])],
        }),
        'component:sw-order-card': unit({ sw_order_card_title: [element('block')] }),
        'component:sw-order-legacy-card': unit({}, { inTarget: [{ rule: 'component_missing', text: 'The component is gone.' }] }),
        'component:sw-order-internal': unit(
            { sw_order_internal_body: [element('block', [{ rule: 'block_missing', text: 'The block is gone.' }])] },
            { isPrivate: true },
        ),
    },
    shared: {
        snippet: { 'sw-order.legacyTitle': element('snippet', [{ rule: 'snippet_missing', text: 'The snippet key is gone.' }]) },
        position: { 'sw-order-detail-legacy': element('position', [{ rule: 'position_missing', text: 'The position is gone.' }]) },
        dataset: {},
    },
};

const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'sw-removed-public-api-'));
const dataFile = path.join(directory, 'public-api.json');

fs.writeFileSync(dataFile, JSON.stringify(DATA));
fs.writeFileSync(path.join(directory, 'without-major.json'), JSON.stringify({ ...DATA, majorVersion: undefined }));
fs.writeFileSync(path.join(directory, 'next-layout.json'), JSON.stringify({ ...DATA, version: 2 }));

const options = [{ dataFile }];
const template = (body) => `<template>\n${body}\n</template>`;
const ORDER_DETAIL = '/plugin/src/extension/sw-order-detail/sw-order-detail.html.twig';
const UNKNOWN = '/plugin/src/acme/acme-card.html.twig';

const scriptTester = new RuleTester({
    languageOptions: { parser: require('@typescript-eslint/parser'), ecmaVersion: 2022, sourceType: 'module' },
});
const templateTester = new RuleTester({
    languageOptions: { parser: require('vue-eslint-parser'), ecmaVersion: 2022 },
});

describe('no-removed-public-api', () => {
    afterAll(() => {
        fs.rmSync(directory, { recursive: true, force: true });
    });

    scriptTester.run('no-removed-public-api in scripts', rule, {
        valid: [
            {
                name: 'an override of a component the major keeps',
                code: "Shopware.Component.override('sw-order-detail', { methods: { onCancel() {} } });",
                options,
            },
            {
                name: 'a member the major keeps',
                code: "Shopware.Component.override('sw-order-detail', { methods: { a() { return this.isLoading; } } });",
                options,
            },
            {
                name: 'a member of a file without target',
                filename: '/plugin/src/acme/acme-card/index.js',
                code: 'export default { methods: { a() { return this.onSave(); } } };',
                options,
            },
            {
                name: 'a member of a component the plugin registers itself',
                code: "Shopware.Component.register('acme-card', { methods: { onSave() {}, a() { return this.onSave(); } } });",
                options,
            },
            {
                name: 'a string that names nothing of the core',
                code: "const key = 'acme.title';",
                options,
            },
            {
                name: 'nothing when the option names another major than the data',
                code: "Shopware.Component.override('sw-order-legacy-card', {});",
                options: [{ dataFile, target: '6.9' }],
            },
            {
                name: 'nothing without a data file',
                code: "Shopware.Component.override('sw-order-legacy-card', { methods: { a() { this.onSave(); } } });",
                options: [{ dataFile: path.join(directory, 'missing.json') }],
            },
            {
                name: 'nothing with a data file without a major',
                code: "Shopware.Component.override('sw-order-legacy-card', {});",
                options: [{ dataFile: path.join(directory, 'without-major.json') }],
            },
            {
                name: 'nothing with a data file of another layout',
                code: "Shopware.Component.override('sw-order-legacy-card', {});",
                options: [{ dataFile: path.join(directory, 'next-layout.json') }],
            },
        ],
        invalid: [
            {
                name: 'an override of a component the major removes',
                code: "Shopware.Component.override('sw-order-legacy-card', {});",
                options,
                errors: [{ message: 'Component sw-order-legacy-card: The component is gone. (6.8)' }],
            },
            {
                name: 'the option names the major of the data',
                code: "Shopware.Component.override('sw-order-legacy-card', {});",
                options: [{ dataFile, target: 'v6.8' }],
                errors: [{ message: 'Component sw-order-legacy-card: The component is gone. (6.8)' }],
            },
            {
                name: 'a member read through this, with the line of the marker',
                code: "Shopware.Component.override('sw-order-detail', { computed: { a() { return this.onSave; } } });",
                options,
                errors: [{ message: `Method onSave of sw-order-detail: ${REMOVED.text} (6.8)` }],
            },
            {
                name: 'a member called through $super',
                code: "Shopware.Component.override('sw-order-detail', { methods: { onSave() { return this.$super('onSave'); } } });",
                options,
                errors: [
                    { message: `Method onSave of sw-order-detail: ${REMOVED.text} (6.8)` },
                    { message: `Method onSave of sw-order-detail: ${REMOVED.text} (6.8)` },
                ],
            },
            {
                name: 'a declared member that the override never passes to $super keeps working',
                code: "Shopware.Component.override('sw-order-detail', { computed: { showModeSetting() { return true; } } });",
                options,
                errors: [
                    {
                        message:
                            'Computed showModeSetting of sw-order-detail: The computed is gone. The override declares its own showModeSetting and keeps working, but the core no longer calls it. (6.8)',
                    },
                ],
            },
            {
                name: 'a snippet key and a position identifier in a script',
                code: "const keys = ['sw-order.legacyTitle', 'sw-order-detail-legacy'];",
                options,
                errors: [
                    { message: 'Snippet key sw-order.legacyTitle: The snippet key is gone. (6.8)' },
                    { message: 'Position identifier sw-order-detail-legacy: The position is gone. (6.8)' },
                ],
            },
        ],
    });

    templateTester.run('no-removed-public-api in templates', rule, {
        valid: [
            {
                name: 'a block the major keeps',
                filename: ORDER_DETAIL,
                code: template('{% block sw_order_detail_content %}{% endblock %}'),
                options,
            },
            {
                name: 'a block that loses a scope variable the override does not use',
                filename: ORDER_DETAIL,
                code: template('{% block sw_order_detail_line_items %}{{ items.length }}{% endblock %}'),
                options,
            },
            {
                name: 'a block of a template without known component, by a name that one core component keeps',
                filename: UNKNOWN,
                code: template('{% block sw_order_card_title %}{% endblock %}'),
                options,
            },
        ],
        invalid: [
            {
                name: 'a block of the override target that the major removes, with its core line',
                filename: ORDER_DETAIL,
                code: template('{% block sw_order_detail_content_tabs_general %}{% endblock %}'),
                options,
                errors: [
                    {
                        message: `Block sw_order_detail_content_tabs_general of sw-order-detail: The block is gone. (6.8, see the Administration at ${GONE.at})`,
                        line: 2,
                    },
                ],
            },
            {
                name: 'a block that loses a scope variable the override uses',
                filename: ORDER_DETAIL,
                code: template('{% block sw_order_detail_line_items %}{{ item.label }}{% endblock %}'),
                options,
                errors: [{ message: 'Block sw_order_detail_line_items of sw-order-detail: The block loses the variable item. (6.8)' }],
            },
            {
                name: 'a block of a template without known component, by its name',
                filename: UNKNOWN,
                code: template('{% block sw_order_detail_content_tabs_general %}{% endblock %}'),
                options,
                errors: [{ message: `Block sw_order_detail_content_tabs_general of sw-order-detail: The block is gone. (6.8, see the Administration at ${GONE.at})` }],
            },
            {
                name: 'a block of a private component, as a hint',
                filename: '/plugin/src/extension/sw-order-internal/sw-order-internal.html.twig',
                code: template('{% block sw_order_internal_body %}{% endblock %}'),
                options,
                errors: [
                    { message: 'Private API, no compatibility promise: Block sw_order_internal_body of sw-order-internal: The block is gone. (6.8)' },
                ],
            },
            {
                name: 'a member read in an override template',
                filename: ORDER_DETAIL,
                code: template('{% block sw_order_detail_content %}{{ onSave() }}{% endblock %}'),
                options,
                errors: [{ message: `Method onSave of sw-order-detail: ${REMOVED.text} (6.8)` }],
            },
            {
                name: 'a snippet key in a template',
                filename: UNKNOWN,
                code: template("<p>{{ $tc('sw-order.legacyTitle') }}</p>"),
                options,
                errors: [{ message: 'Snippet key sw-order.legacyTitle: The snippet key is gone. (6.8)' }],
            },
        ],
    });
});
