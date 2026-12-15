/**
 * @sw-package framework
 */

const fs = require('fs');
const os = require('os');
const path = require('path');
const { Linter, RuleTester } = require('eslint');
const rule = require('./no-unknown-public-api');

const element = (kind, extra = {}) => ({ kind, existsNow: true, isPrivate: false, inTarget: [], ...extra });
const unit = (elements, extra = {}) => ({ isPrivate: false, existsNow: true, inTarget: [], elements, ...extra });

const DATA = {
    version: 1,
    majorFlag: 'v6.8.0.0',
    majorVersion: 'v6.8.0',
    units: {
        'component:sw-order-detail': unit({
            sw_order_detail_content: [element('block')],
            sw_order_detail_tabs_v2: [element('block', { existsNow: false })],
            onSave: [element('method')],
            loadOrder: [element('method', { isPrivate: true })],
            isLoading: [element('data')],
        }),
        'component:sw-order-internal': unit(
            { sw_order_internal_body: [element('block')], refresh: [element('method', { isPrivate: true })] },
            { isPrivate: true },
        ),
    },
    shared: {
        snippet: {
            'sw-order.title': element('snippet'),
            'sw-order.newTitle': element('snippet', { existsNow: false }),
        },
        position: { 'sw-order-detail-base': element('position') },
        dataset: {},
    },
};

const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'sw-unknown-public-api-'));
const dataFile = path.join(directory, 'public-api.json');

fs.writeFileSync(dataFile, JSON.stringify(DATA));
fs.mkdirSync(path.join(directory, 'plugin/src/module/acme/snippet'), { recursive: true });
fs.mkdirSync(path.join(directory, 'plugin/src/app'), { recursive: true });
fs.mkdirSync(path.join(directory, 'plugin/snippet/cms'), { recursive: true });
fs.writeFileSync(
    path.join(directory, 'plugin/src/main.js'),
    ["import './app/main';", "import deDE from './../snippet/cms/de-DE';", "Shopware.Locale.extend('de-DE', deDE);"].join(
        '\n',
    ),
);
fs.writeFileSync(
    path.join(directory, 'plugin/src/app/main.js'),
    [
        "import '../module/acme';",
        "import nlNL from '../../snippet/cms/nl-NL.json';",
        "import acmeSnippets from './acme-snippets';",
        'const { Locale } = Shopware;',
        "Locale.extend('nl-NL', nlNL);",
        "Locale.extend('nl-NL', acmeSnippets);",
    ].join('\n'),
);
// Parses as JSON, so only the file type keeps it from counting
fs.writeFileSync(
    path.join(directory, 'plugin/src/app/acme-snippets.js'),
    JSON.stringify({ 'sw-order': { acme: { scriptTitle: 'Acme' } } }),
);
fs.mkdirSync(path.join(directory, 'plugin/src/module/acme'), { recursive: true });
fs.writeFileSync(
    path.join(directory, 'plugin/src/module/acme/snippets.ts'),
    [
        "import frFR from '../../../snippet/cms/fr-FR.json';",
        "Shopware.Locale.extend('fr-FR', frFR as Record<string, unknown>);",
    ].join('\n'),
);
fs.writeFileSync(
    path.join(directory, 'plugin/snippet/cms/fr-FR.json'),
    JSON.stringify({ 'sw-order': { acme: { cmsText: 'Acme' } } }),
);
fs.writeFileSync(
    path.join(directory, 'plugin/snippet/cms/da-DK.json'),
    JSON.stringify({ 'sw-order': { acme: { laterTitle: 'Acme' } } }),
);
fs.writeFileSync(
    path.join(directory, 'plugin/src/module/acme/later.js'),
    "import daDK from '../../../snippet/cms/da-DK.json';\n",
);
fs.utimesSync(path.join(directory, 'plugin/src/module/acme/later.js'), 1, 1);
fs.writeFileSync(
    path.join(directory, 'plugin/snippet/cms/de-DE.json'),
    JSON.stringify({ 'sw-order': { acme: { cmsTitle: 'Acme' } } }),
);
fs.writeFileSync(
    path.join(directory, 'plugin/snippet/cms/nl-NL.json'),
    JSON.stringify({ 'sw-order': { acme: { cmsLabel: 'Acme' } } }),
);
fs.writeFileSync(
    path.join(directory, 'plugin/snippet/cms/en-GB.json'),
    JSON.stringify({ 'sw-order': { acme: { cmsHint: 'Acme' } } }),
);
fs.writeFileSync(
    path.join(directory, 'plugin/src/module/acme/snippet/en-GB.json'),
    JSON.stringify({ 'sw-order': { acme: { title: 'Acme' } } }),
);
fs.mkdirSync(path.join(directory, 'plugin/src/module/acme/i18n'), { recursive: true });
fs.writeFileSync(
    path.join(directory, 'plugin/src/module/acme/i18n/de-DE.json'),
    JSON.stringify({ 'sw-order': { acme: { label: 'Acme' } } }),
);
fs.writeFileSync(
    path.join(directory, 'plugin/src/app/administration.json'),
    JSON.stringify({ 'sw-order': { acme: { hint: 'Acme' } } }),
);
fs.writeFileSync(
    path.join(directory, 'plugin/src/module/acme/snippet/config.json'),
    JSON.stringify({ 'sw-order': { acme: { setting: 'Acme' } } }),
);

const options = [{ dataFile }];
const template = (body) => `<template>\n${body}\n</template>`;
const ORDER_DETAIL = '/plugin/src/extension/sw-order-detail/sw-order-detail.html.twig';
const PRIVATE_PREFIX = 'Private API, no compatibility promise: ';

const scriptTester = new RuleTester({
    languageOptions: { parser: require('@typescript-eslint/parser'), ecmaVersion: 2022, sourceType: 'module' },
});
const templateTester = new RuleTester({
    languageOptions: { parser: require('vue-eslint-parser'), ecmaVersion: 2022 },
});

describe('no-unknown-public-api', () => {
    afterAll(() => {
        fs.rmSync(directory, { recursive: true, force: true });
    });

    scriptTester.run('no-unknown-public-api in scripts', rule, {
        valid: [
            {
                name: '$super of a member the component has',
                code: "Shopware.Component.override('sw-order-detail', { methods: { onSave() { return this.$super('onSave'); } } });",
                options,
            },
            {
                name: '$super in an override of a component the data does not know, such as one of another plugin',
                code: "Shopware.Component.override('sw-acme-card', { methods: { onSave() { return this.$super('onSave'); } } });",
                options,
            },
            {
                name: 'an override of a component the data does not know',
                code: "Shopware.Component.override('sw-acme-card', {});",
                options,
            },
            {
                name: 'a public member of a public component',
                code: "Shopware.Component.override('sw-order-detail', { methods: { a() { return this.onSave(); } } });",
                options,
            },
            {
                name: 'a snippet key that only the major state has',
                code: "const key = 'sw-order.newTitle';",
                options,
            },
            {
                name: 'a snippet key in a namespace of the plugin',
                code: "const key = 'acme-order.title';",
                options,
            },
            {
                name: 'a snippet key in a namespace of the core that the extension defines itself, or a group of them',
                filename: path.join(directory, 'plugin/src/app/acme-listing.js'),
                code: "const keys = ['sw-order.acme.title', 'sw-order.acme'];",
                options,
            },
            {
                name: 'a snippet key the extension defines in a file the server loads outside a snippet folder',
                filename: path.join(directory, 'plugin/src/app/acme-listing.js'),
                code: "const keys = ['sw-order.acme.label', 'sw-order.acme.hint'];",
                options,
            },
            /**
             * @regression
             * @see https://github.com/shopware/shopware/pull/24079
             */
            {
                name: 'a snippet key from a file outside the main.js folder that a script registers with Shopware.Locale.extend',
                filename: path.join(directory, 'plugin/src/module/acme/index.js'),
                code: "const key = this.$tc('sw-order.acme.cmsTitle');",
                options,
            },
            {
                name: 'a snippet key from a file that a script registers with Locale.extend of Shopware',
                filename: path.join(directory, 'plugin/src/module/acme/index.js'),
                code: "const key = this.$tc('sw-order.acme.cmsLabel');",
                options,
            },
            {
                name: 'a snippet key from a file that a script registers with Locale.extend and a type cast',
                filename: path.join(directory, 'plugin/src/module/acme/index.js'),
                code: "const key = this.$tc('sw-order.acme.cmsText');",
                options,
            },
            {
                name: 'a string in a core namespace that is no snippet key',
                code: "const values = ['sw-order', 'sw-order.', 'sw-order is open'];",
                options,
            },
            {
                name: 'a key in a template literal with expressions',
                code: 'const key = `sw-order.${name}.label`;',
                options,
            },
            {
                name: 'a field path in a Criteria call',
                code: "criteria.addFilter(Shopware.Data.Criteria.equals('sw-order.code', code), Criteria.sort(`sw-order.name`));",
                options,
            },
            {
                name: 'the prefix of a key built at runtime',
                code: "const label = this.$tc('sw-order.missing.label' + this.suffix);",
                options,
            },
            {
                name: 'a position identifier',
                code: "const position = 'sw-order-detail-base';",
                options,
            },
            {
                name: 'nothing without a data file',
                code: "Shopware.Component.override('sw-order-internal', { methods: { a() { this.$super('gone'); } } });",
                options: [{ dataFile: path.join(directory, 'missing.json') }],
            },
            {
                name: 'no hint on a private component or a private member with privateHints off',
                code: [
                    "Shopware.Component.override('sw-order-internal', { methods: { refresh() { return this.$super('refresh'); } } });",
                    "Shopware.Component.override('sw-order-detail', { methods: { a() { return this.loadOrder(); } } });",
                ].join('\n'),
                options: [{ dataFile, privateHints: false }],
            },
        ],
        invalid: [
            {
                name: 'a name not found with privateHints off, next to uses that only get a hint',
                code: [
                    "Shopware.Component.override('sw-order-internal', {});",
                    'Shopware.Component.override(\'sw-order-detail\', { methods: { onCancel() { this.loadOrder(); return this.$super(\'onCancel\'); } } });',
                ].join('\n'),
                options: [{ dataFile, privateHints: false }],
                errors: [{ message: "$super('onCancel'): onCancel not found in sw-order-detail.", line: 2 }],
            },
            {
                name: '$super of a name the component does not have',
                code: "Shopware.Component.override('sw-order-detail', { methods: { onCancel() { return this.$super('onCancel'); } } });",
                options,
                errors: [{ message: "$super('onCancel'): onCancel not found in sw-order-detail." }],
            },
            {
                name: '$super of a name the component only has as data',
                code: "Shopware.Component.override('sw-order-detail', { computed: { isLoading() { return this.$super('isLoading'); } } });",
                options,
                errors: [{ message: "$super('isLoading'): isLoading not found in sw-order-detail." }],
            },
            {
                name: 'a snippet key in a namespace of the core that no state has',
                code: "const key = this.$tc('sw-order.legacyTitle');",
                options,
                errors: [{ message: 'Snippet key sw-order.legacyTitle not found in the Administration.' }],
            },
            {
                name: 'a snippet key in a namespace of the core that the extension does not define',
                filename: path.join(directory, 'plugin/src/module/acme/index.js'),
                code: "const key = 'sw-order.acme.subtitle';",
                options,
                errors: [{ message: 'Snippet key sw-order.acme.subtitle not found in the Administration.' }],
            },
            {
                name: 'a snippet key that only a file the server does not load defines',
                filename: path.join(directory, 'plugin/src/module/acme/index.js'),
                code: "const key = 'sw-order.acme.setting';",
                options,
                errors: [{ message: 'Snippet key sw-order.acme.setting not found in the Administration.' }],
            },
            {
                name: 'a snippet key from a file outside the main.js folder that no script registers',
                filename: path.join(directory, 'plugin/src/module/acme/index.js'),
                code: "const key = 'sw-order.acme.cmsHint';",
                options,
                errors: [{ message: 'Snippet key sw-order.acme.cmsHint not found in the Administration.' }],
            },
            {
                name: 'a snippet key that only a script module passed to Locale.extend defines',
                filename: path.join(directory, 'plugin/src/module/acme/index.js'),
                code: "const key = 'sw-order.acme.scriptTitle';",
                options,
                errors: [{ message: 'Snippet key sw-order.acme.scriptTitle not found in the Administration.' }],
            },
            {
                name: 'the override of a private component, once per file',
                code: [
                    "Shopware.Component.override('sw-order-internal', {});",
                    "Shopware.Component.override('sw-order-internal', {});",
                ].join('\n'),
                options,
                errors: [{ message: `${PRIVATE_PREFIX}Component sw-order-internal is private.`, line: 1 }],
            },
            {
                name: 'a private member of a public component, per use',
                code: [
                    "Shopware.Component.override('sw-order-detail', {",
                    '    methods: { a() { return this.loadOrder() || this.loadOrder(); } },',
                    '});',
                ].join('\n'),
                options,
                errors: [
                    { message: `${PRIVATE_PREFIX}Method loadOrder of sw-order-detail is private.`, column: 29 },
                    { message: `${PRIVATE_PREFIX}Method loadOrder of sw-order-detail is private.`, column: 49 },
                ],
            },
            {
                name: 'a private member the override redeclares, at its declaration and its super call',
                code: [
                    "Shopware.Component.override('sw-order-detail', {",
                    '    methods: { loadOrder() { return this.$super(\'loadOrder\'); }, a() { return this.loadOrder(); } },',
                    '});',
                ].join('\n'),
                options,
                errors: [
                    { message: `${PRIVATE_PREFIX}Method loadOrder of sw-order-detail is private.`, column: 16 },
                    { message: `${PRIVATE_PREFIX}Method loadOrder of sw-order-detail is private.`, column: 49 },
                ],
            },
            {
                name: 'a member of a private component only through the hint on the override',
                code: "Shopware.Component.override('sw-order-internal', { methods: { refresh() { return this.refresh(); } } });",
                options,
                errors: [{ message: `${PRIVATE_PREFIX}Component sw-order-internal is private.` }],
            },
        ],
    });

    templateTester.run('no-unknown-public-api in templates', rule, {
        valid: [
            {
                name: 'a block the component has',
                filename: ORDER_DETAIL,
                code: template('{% block sw_order_detail_content %}{% endblock %}'),
                options,
            },
            {
                name: 'a block that only the major state has',
                filename: ORDER_DETAIL,
                code: template('{% block sw_order_detail_tabs_v2 %}{% endblock %}'),
                options,
            },
            {
                name: 'a block the plugin adds inside an overridden one',
                filename: ORDER_DETAIL,
                code: template('{% block sw_order_detail_content %}{% block acme_order_note %}{% endblock %}{% endblock %}'),
                options,
            },
            {
                name: 'a block of a component the data does not know, such as one of another plugin',
                filename: '/plugin/src/extension/sw-acme-card/sw-acme-card.html.twig',
                code: template('{% block sw_acme_card_body %}{% endblock %}'),
                options,
            },
            {
                name: 'a block of a template without known component',
                filename: '/plugin/src/acme/acme-card.html.twig',
                code: template('{% block sw_order_detail_gone %}{% endblock %}'),
                options,
            },
            {
                name: 'the value of a static data attribute',
                filename: ORDER_DETAIL,
                code: template('{% block sw_order_detail_content %}<a data-analytics-id="sw-order.open-link"></a>{% endblock %}'),
                options,
            },
            {
                name: 'a snippet key the core has, in a template',
                filename: ORDER_DETAIL,
                code: template("{% block sw_order_detail_content %}{{ $tc('sw-order.title') }}{% endblock %}"),
                options,
            },
        ],
        invalid: [
            {
                name: 'a block that no state of the component has',
                filename: ORDER_DETAIL,
                code: template('{% block sw_order_detail_gone %}{% endblock %}'),
                options,
                errors: [
                    {
                        message:
                            'Block sw_order_detail_gone not found in sw-order-detail. None of the blocks of this template is in sw-order-detail, so the whole template has no effect.',
                    },
                ],
            },
            {
                name: 'a block that no state of the component has, next to one it has',
                filename: ORDER_DETAIL,
                code: template('{% block sw_order_detail_gone %}{% endblock %}\n{% block sw_order_detail_content %}{% endblock %}'),
                options,
                errors: [{ message: 'Block sw_order_detail_gone not found in sw-order-detail.' }],
            },
            {
                name: 'a block that no state of the component has, around one it has',
                filename: ORDER_DETAIL,
                code: template('{% block acme_wrapper %}{% block sw_order_detail_content %}{% endblock %}{% endblock %}'),
                options,
                errors: [{ message: 'Block acme_wrapper not found in sw-order-detail.' }],
            },
            {
                name: 'a snippet key the core lacks, in a static attribute of a component',
                filename: ORDER_DETAIL,
                code: template('{% block sw_order_detail_content %}<acme-option label="sw-order.legacyTitle" />{% endblock %}'),
                options,
                errors: [{ message: 'Snippet key sw-order.legacyTitle not found in the Administration.' }],
            },
            {
                name: 'a private member of a public component in a template',
                filename: ORDER_DETAIL,
                code: template('{% block sw_order_detail_content %}{{ loadOrder() }}{% endblock %}'),
                options,
                errors: [{ message: `${PRIVATE_PREFIX}Method loadOrder of sw-order-detail is private.` }],
            },
        ],
    });

    it('sees a Locale.extend call that is added to a script while ESLint keeps running', () => {
        const linted = path.join(directory, 'plugin/src/module/acme/index.js');
        const script = path.join(directory, 'plugin/src/module/acme/later.js');
        const lint = () =>
            new Linter({ cwd: directory })
                .verify(
                    "const key = 'sw-order.acme.laterTitle';",
                    [
                        {
                            files: ['**/*.js'],
                            languageOptions: { ecmaVersion: 2022, sourceType: 'module' },
                            plugins: { probe: { rules: { 'no-unknown-public-api': rule } } },
                            rules: { 'probe/no-unknown-public-api': ['warn', ...options] },
                        },
                    ],
                    { filename: linted },
                )
                .map(({ message }) => message);

        expect(lint()).toEqual(['Snippet key sw-order.acme.laterTitle not found in the Administration.']);

        fs.writeFileSync(
            script,
            "import daDK from '../../../snippet/cms/da-DK.json';\nShopware.Locale.extend('da-DK', daDK);\n",
        );
        fs.utimesSync(script, 2, 2);

        expect(lint()).toEqual([]);
    });
});
