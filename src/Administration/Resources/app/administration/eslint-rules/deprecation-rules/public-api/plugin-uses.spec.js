/**
 * @sw-package framework
 */

const fs = require('fs');
const os = require('os');
const path = require('path');
const { Linter } = require('eslint');
const { definePluginUses } = require('./plugin-uses');

const probe = {
    meta: { type: 'problem', schema: [] },
    create(context) {
        return definePluginUses(context, ({ loc, content, ...use }) => {
            context.report({
                loc,
                message: JSON.stringify({ ...use, line: loc.start.line, ...(content ? { content: content.trim() } : {}) }),
            });
        });
    },
};

const plugin = fs.mkdtempSync(path.join(os.tmpdir(), 'sw-plugin-uses-'));

function write(file, content) {
    fs.mkdirSync(path.dirname(path.join(plugin, file)), { recursive: true });
    fs.writeFileSync(path.join(plugin, file), content);

    return path.join(plugin, file);
}

function usesOf(file, code) {
    const isTemplate = /\.(twig|vue)$/.test(file);
    const messages = new Linter({ cwd: plugin }).verify(
        code,
        [
            {
                files: ['**/*.js', '**/*.twig', '**/*.vue'],
                languageOptions: {
                    parser: isTemplate ? require('vue-eslint-parser') : require('@typescript-eslint/parser'),
                    ecmaVersion: 2022,
                    sourceType: 'module',
                },
                plugins: { probe: { rules: { uses: probe } } },
                rules: { 'probe/uses': 'error' },
            },
        ],
        { filename: write(file, code) },
    );

    expect(messages.filter(({ fatal }) => fatal)).toEqual([]);

    return messages.map(({ message }) => JSON.parse(message));
}

describe('eslint-rules/deprecation-rules/public-api/plugin-uses', () => {
    afterAll(() => {
        fs.rmSync(plugin, { recursive: true, force: true });
    });

    /** @characterization */
    it('finds the component an override and an extension build on', () => {
        const uses = usesOf(
            'src/overrides.js',
            [
                "Shopware.Component.override('sw-order-list', {});",
                "Shopware.Component.extend('acme-list', 'sw-product-list', {});",
            ].join('\n'),
        );

        expect(uses.filter(({ kind }) => kind === 'component')).toEqual([
            { kind: 'component', units: ['sw-order-list'], name: 'sw-order-list', via: 'target', line: 1 },
            { kind: 'component', units: ['sw-product-list'], name: 'sw-product-list', via: 'target', line: 2 },
        ]);
    });

    /** @characterization */
    it('finds the members an override declares, with whether it calls $super for each of them', () => {
        const uses = usesOf(
            'src/declared.js',
            [
                "Shopware.Component.override('sw-order-list', {",
                '    data() { return { ownState: true }; },',
                "    computed: { listColumns() { return this.$super('listColumns'); }, total() { return 1; } },",
                "    inject: ['repositoryFactory'],",
                '});',
            ].join('\n'),
        );

        expect(uses.filter(({ via }) => via === 'declared')).toEqual([
            {
                kind: 'member',
                units: ['sw-order-list'],
                name: 'listColumns',
                via: 'declared',
                memberKinds: ['computed'],
                callsSuper: true,
                line: 3,
            },
            {
                kind: 'member',
                units: ['sw-order-list'],
                name: 'total',
                via: 'declared',
                memberKinds: ['computed'],
                callsSuper: false,
                line: 3,
            },
            {
                kind: 'member',
                units: ['sw-order-list'],
                name: 'repositoryFactory',
                via: 'declared',
                memberKinds: ['inject'],
                line: 4,
            },
        ]);
    });

    /** @characterization */
    it('finds a member that an override calls through $super', () => {
        const uses = usesOf(
            'src/super.js',
            "Shopware.Component.override('sw-order-list', { methods: { onSave() { return this.$super('onSave'); } } });",
        );

        expect(uses).toContainEqual({
            kind: 'member',
            units: ['sw-order-list'],
            name: 'onSave',
            via: 'super',
            memberKinds: ['method', 'computed'],
            line: 1,
        });
    });

    /** @characterization */
    it('finds the computed whose getter or setter an override calls through $super', () => {
        const uses = usesOf(
            'src/super-getter.js',
            "Shopware.Component.override('sw-order-list', { computed: { total: { get() { return this.$super('total.get'); } } } });",
        );

        expect(uses).toContainEqual({
            kind: 'member',
            units: ['sw-order-list'],
            name: 'total',
            via: 'super',
            memberKinds: ['method', 'computed'],
            line: 1,
        });
    });

    /** @characterization */
    it('finds what an override reads through this, but not what it declares in its own data', () => {
        const uses = usesOf(
            'src/this.js',
            [
                "Shopware.Component.override('sw-order-list', {",
                '    data() { return { ownState: true }; },',
                '    methods: { a() { const { isLoading } = this; return this.orders && this.ownState; } },',
                '});',
            ].join('\n'),
        );

        expect(uses.filter(({ via }) => via === 'this').map(({ name }) => name)).toEqual([
            'isLoading',
            'orders',
        ]);
    });

    /**
     * An extension that declares a prop of the core component itself reads and watches its own prop, yet each read
     * was reported as a use of the core prop.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24073
     */
    it('finds the members an extension declares itself, but not where it reads or watches them', () => {
        const uses = usesOf(
            'src/own-members.js',
            [
                "Shopware.Component.extend('acme-listing', 'sw-entity-listing', {",
                '    props: { items: { type: Array } },',
                "    inject: ['repositoryFactory'],",
                '    computed: { total() { return this.items.length; } },',
                "    watch: { items() { this.repositoryFactory.create('acme'); }, isLoading() {} },",
                '    methods: { load() { return this.total + this.page; } },',
                '});',
            ].join('\n'),
        );

        expect(
            uses.filter(({ kind }) => kind === 'member').map(({ via, name, line }) => `${via} ${name} ${line}`),
        ).toEqual([
            'declared items 2',
            'declared repositoryFactory 3',
            'declared total 4',
            'declared isLoading 5',
            'declared load 6',
            'this page 6',
        ]);
    });

    /**
     * Options that two lazy calls register belonged only to the first one.
     * @regression
     * @see https://github.com/shopware/shopware/issues/22817
     */
    it('gives a use in options that several calls register every component they build on', () => {
        write('src/main.js', '');
        write(
            'src/module/acme/index.js',
            [
                "Shopware.Component.extend('acme-importer', 'sw-import-export-importer', () => import('./view/profiles'));",
                "Shopware.Component.extend('acme-exporter', 'sw-import-export-exporter', () => import('./view/profiles'));",
            ].join('\n'),
        );
        const units = ['sw-import-export-importer', 'sw-import-export-exporter'];

        const uses = usesOf('src/module/acme/view/profiles.js', 'export default { computed: { profiles() { return this.selectedProfile; } } };');

        expect(uses.filter(({ kind }) => kind === 'member')).toEqual([
            { kind: 'member', units, name: 'profiles', via: 'declared', memberKinds: ['computed'], callsSuper: false, line: 1 },
            { kind: 'member', units, name: 'selectedProfile', via: 'this', line: 1 },
        ]);
    });

    /** @characterization */
    it('finds no member in a component the file registers itself', () => {
        const uses = usesOf(
            'src/own.js',
            "Shopware.Component.register('acme-list', { methods: { a() { return this.orders; } } });",
        );

        expect(uses.filter(({ kind }) => kind === 'member')).toEqual([]);
    });

    /** @characterization */
    it('finds what an override template reads from the component', () => {
        write('src/extension/sw-order-list/index.js', "import template from './sw-order-list.html.twig';\nexport default { template };");

        const uses = usesOf(
            'src/extension/sw-order-list/sw-order-list.html.twig',
            '<template>{% block sw_order_list_grid %}<div v-for="order in orders">{{ order.id }} {{ isLoading }}</div>{% endblock %}</template>',
        );

        expect(uses.filter(({ via }) => via === 'template')).toEqual([
            { kind: 'member', units: ['sw-order-list'], name: 'orders', via: 'template', line: 1 },
            { kind: 'member', units: ['sw-order-list'], name: 'isLoading', via: 'template', line: 1 },
        ]);
    });

    /** @characterization */
    it('finds the blocks an override template overrides, with their content and whether they stand in another one', () => {
        write('src/extension/sw-order-detail/index.js', "import template from './sw-order-detail.html.twig';\nexport default { template };");

        const uses = usesOf(
            'src/extension/sw-order-detail/sw-order-detail.html.twig',
            [
                '<template>',
                '{% block sw_order_detail_content %}',
                '    {% block sw_order_detail_content_tabs %}{{ item.id }}{% endblock %}',
                '{% endblock %}',
                '{# {% block sw_order_detail_commented %}{% endblock %} #}',
                '</template>',
            ].join('\n'),
        );

        expect(uses.filter(({ kind }) => kind === 'block')).toEqual([
            {
                kind: 'block',
                units: ['sw-order-detail'],
                name: 'sw_order_detail_content',
                via: 'target',
                line: 2,
                content: '{% block sw_order_detail_content_tabs %}{{ item.id }}{% endblock %}',
                nested: false,
                templateBlocks: ['sw_order_detail_content', 'sw_order_detail_content_tabs'],
            },
            {
                kind: 'block',
                units: ['sw-order-detail'],
                name: 'sw_order_detail_content_tabs',
                via: 'target',
                line: 3,
                content: '{{ item.id }}',
                nested: true,
                templateBlocks: ['sw_order_detail_content', 'sw_order_detail_content_tabs'],
            },
        ]);
    });

    /** @characterization */
    it('finds a block of a template without known component, without a unit', () => {
        const uses = usesOf('src/acme/acme-card.html.twig', '<template>{% block sw_card_title %}{% endblock %}</template>');

        expect(uses).toEqual([
            { kind: 'block', units: [], name: 'sw_card_title', via: 'target', line: 1, nested: false, templateBlocks: ['sw_card_title'] },
        ]);
    });

    /** @characterization */
    it('finds no block and no member in the template of a component the plugin registers itself', () => {
        write('src/acme-card/index.js', "import template from './acme-card.html.twig';\nShopware.Component.register('acme-card', { template });");

        expect(usesOf('src/acme-card/acme-card.html.twig', '<template>{% block sw_card_title %}{{ title }}{% endblock %}</template>')).toEqual([]);
    });

    /** @characterization */
    it('finds strings in scripts and templates that may be a snippet key, a position identifier or a data set', () => {
        const scriptUses = usesOf('src/strings.js', "const key = $tc('sw-order.list.title');");
        const templateUses = usesOf('src/acme/acme.html.twig', '<template><div position-identifier="sw-order-detail-base">{{ $tc(\'sw-order.title\') }}</div></template>');

        expect(scriptUses).toEqual([
            { kind: 'literal', units: [], name: 'sw-order.list.title', via: 'literal', line: 1 },
        ]);
        expect(templateUses).toEqual([
            { kind: 'literal', units: [], name: 'sw-order-detail-base', via: 'literal', line: 1 },
            { kind: 'literal', units: [], name: 'sw-order.title', via: 'literal', line: 1 },
        ]);
    });

    /** @characterization */
    it('finds no string in a template literal with expressions, whose parts are no whole name', () => {
        expect(usesOf('src/strings.js', 'const key = `sw-order.list.${name}`; const whole = `sw-order.title`;')).toEqual([
            { kind: 'literal', units: [], name: 'sw-order.title', via: 'literal', line: 1 },
        ]);
    });

    it('finds no field path of a Criteria call and no value of a static data attribute', () => {
        const scriptUses = usesOf('src/strings.js', "Shopware.Data.Criteria.equals('locale.code', code); this.$tc('locale.title');");
        const templateUses = usesOf('src/acme/acme.html.twig', '<template><a data-analytics-id="sw-order.open" label="sw-order.title"></a></template>');

        expect(scriptUses).toEqual([{ kind: 'literal', units: [], name: 'locale.title', via: 'literal', line: 1 }]);
        expect(templateUses).toEqual([{ kind: 'literal', units: [], name: 'sw-order.title', via: 'literal', line: 1 }]);
    });

    it('finds no string that is an operand of +, which only starts or ends the name', () => {
        expect(usesOf('src/strings.js', "const key = 'sw-order.list.' + name; const end = prefix + `sw-order.title`;")).toEqual([]);
    });

    /** @characterization */
    it('finds nothing in a spec file', () => {
        expect(usesOf('src/overrides.spec.js', "Shopware.Component.override('sw-order-list', {}); const key = 'a.b';")).toEqual([]);
    });
});
