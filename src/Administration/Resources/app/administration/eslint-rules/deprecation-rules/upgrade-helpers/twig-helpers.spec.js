/**
 * @sw-package framework
 *
 * Covers findBlocks() of twig-block-overrides.js and twig-target.js.
 */

const fs = require('fs');
const os = require('os');
const path = require('path');
const { findBlocks } = require('./twig-block-overrides');
const { twigTargets, templateOwner } = require('./twig-target');

describe('findBlocks', () => {
    it('finds blocks with the range of their name, also with extra whitespace and trim markers', () => {
        const text = '{% block sw_a %}\n{%  block sw_b %}{% endblock %}\n{%- block sw_c -%}{% endblock sw_c %}{% endblock %}';
        const blocks = findBlocks(text);

        expect(blocks.map(({ name }) => name)).toEqual(['sw_a', 'sw_b', 'sw_c']);
        blocks.forEach(({ name, nameRange }) => expect(text.slice(...nameRange)).toBe(name));
    });
});

describe('twig-target', () => {
    let directory;

    const contextFor = (file) => ({ physicalFilename: path.join(directory, file) });
    const write = (file, content) => {
        fs.mkdirSync(path.dirname(path.join(directory, file)), { recursive: true });
        fs.writeFileSync(path.join(directory, file), content);
    };

    beforeEach(() => {
        directory = fs.mkdtempSync(path.join(os.tmpdir(), 'sw-twig-target-'));
    });

    afterEach(() => {
        fs.rmSync(directory, { recursive: true, force: true });
    });

    it('reads the override target from the script next to the template', () => {
        write('acme/index.js', "import template from './acme.html.twig';\nShopware.Component.override('sw-order-list', { template });");
        write('acme/acme.html.twig', '');

        expect(twigTargets(contextFor('acme/acme.html.twig'))).toEqual(['sw-order-list']);
    });

    it('reads every script of the folder, not only index.js, and ignores specs', () => {
        write('acme/sw-order-list.js', "import template from './sw-order-list.html.twig';\nComponent.override('sw-order-list', { template });");
        write('acme/sw-order-list.spec.js', "Component.override('sw-product-list', {});");

        expect(twigTargets(contextFor('acme/sw-order-list.html.twig'))).toEqual(['sw-order-list']);
    });

    it('uses the base of an extension', () => {
        write('acme/index.ts', "Component.extend('acme-list', 'sw-order-list', {});");

        expect(twigTargets(contextFor('acme/acme-list.html.twig'))).toEqual(['sw-order-list']);
    });

    it('knows the templates of components the extension registers itself', () => {
        write('acme-copy/acme-copy.js', "import template from './acme-copy.html.twig';\nShopware.Component.register('acme-copy', { template });");
        write('acme-copy/index.js', "import './acme-copy';");
        write('acme-element/index.ts', "Shopware.Component.register('sw-cms-el-config-acme', () => import('./config'));");
        write('acme-element/config/index.ts', 'export default { template };');
        write('acme-list/index.js', "Shopware.Component.register('acme-list', {});\nShopware.Component.override('sw-order-list', {});");

        expect(templateOwner(contextFor('acme-copy/acme-copy.html.twig'))).toEqual({ targets: [], ownComponent: true });
        expect(templateOwner(contextFor('acme-element/config/sw-cms-el-config-acme.html.twig')).ownComponent).toBe(true);
        expect(templateOwner(contextFor('acme-list/acme-list.html.twig'))).toEqual({ targets: ['sw-order-list'], ownComponent: false });
    });

    /**
     * The template of a component the extension registers itself was given to an override in the same folder, so its
     * blocks were looked up in that core component.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24073
     */
    it('gives a template to the call that receives it, not to an override next to it', () => {
        write(
            'acme-list/index.js',
            [
                "import template from './acme-list.html.twig';",
                "Shopware.Component.override('sw-modal', { computed: { size() { return 'large'; } } });",
                "Shopware.Component.register('acme-list', {",
                '    template,',
                '});',
            ].join('\n'),
        );
        write(
            'acme-detail/index.js',
            [
                "import seoTemplate from './sw-product-seo-form.html.twig';",
                "import './acme-panel';",
                "Shopware.Component.override('sw-product-seo-form', { template: seoTemplate });",
                "Shopware.Component.override('sw-product-detail', {});",
            ].join('\n'),
        );
        write('acme-detail/acme-panel.js', "import template from './acme-panel.html.twig';\nShopware.Component.register('acme-panel', { template });");

        expect(templateOwner(contextFor('acme-list/acme-list.html.twig'))).toEqual({ targets: [], ownComponent: true });
        expect(templateOwner(contextFor('acme-detail/acme-panel.html.twig'))).toEqual({ targets: [], ownComponent: true });
        expect(templateOwner(contextFor('acme-detail/sw-product-seo-form.html.twig'))).toEqual({
            targets: ['sw-product-seo-form'],
            ownComponent: false,
        });
    });

    /**
     * A template that two overrides in different folders import got only the target of its own folder.
     * @regression
     * @see https://github.com/shopware/shopware/issues/22817
     */
    it('takes the targets of every override that imports the template, also from a folder next to its own', () => {
        write('extension/sw-sales-channel-detail/index.js', "import template from './sw-sales-channel-detail.html.twig';\nShopware.Component.override('sw-sales-channel-detail', { template });");
        write('extension/sw-sales-channel-create/index.js', "import template from '../sw-sales-channel-detail/sw-sales-channel-detail.html.twig';\nShopware.Component.override('sw-sales-channel-create', { template });");
        write('extension/sw-sales-channel-detail/sw-sales-channel-detail.html.twig', '');

        expect(templateOwner(contextFor('extension/sw-sales-channel-detail/sw-sales-channel-detail.html.twig'))).toEqual({
            targets: ['sw-sales-channel-detail', 'sw-sales-channel-create'],
            ownComponent: false,
        });
    });

    /**
     * A template of a component that a destructured `extend` registers lazily had no target.
     * @regression
     * @see https://github.com/shopware/shopware/issues/22817
     */
    it('follows a lazy extend through a name destructured from Component', () => {
        write('src/main.ts', "import './module/acme';");
        write('src/module/acme/index.ts', "const { extend } = Shopware.Component;\nextend('acme-rule-select', 'sw-select-rule-create', () => import('./component/acme-rule-select'));");
        write('src/module/acme/component/acme-rule-select/index.ts', "import template from './acme-rule-select.html.twig';\nexport default { template };");

        expect(twigTargets(contextFor('src/module/acme/component/acme-rule-select/acme-rule-select.html.twig'))).toEqual([
            'sw-select-rule-create',
        ]);
    });

    describe('with a lazy registration in a folder above', () => {
        beforeEach(() => {
            write('src/main.ts', "import './module/acme';");
            write(
                'src/module/acme/index.ts',
                [
                    "Component.extend('acme-entity-listing', 'sw-entity-listing', () => import('./component/acme-entity-listing'));",
                    "Component.override('sw-order-detail', () => import('./page/order'));",
                    "Component.register('sw-acme-card', () => import('./component/sw-acme-card'));",
                    "componentOverride('sw-product-list', () => import('./page/sw-product-list'));",
                ].join('\n'),
            );
        });

        /** @characterization */
        it('follows an extend to a folder named after the new component', () => {
            write('src/module/acme/component/acme-entity-listing/index.ts', "import template from './acme-entity-listing.html.twig';\nexport default { template };");

            expect(templateOwner(contextFor('src/module/acme/component/acme-entity-listing/acme-entity-listing.html.twig'))).toEqual({
                targets: ['sw-entity-listing'],
                ownComponent: false,
            });
        });

        /** @characterization */
        it('follows an override two folders up', () => {
            write('src/module/acme/page/order/index.ts', "import template from './sw-order-detail.html.twig';\nexport default { template };");

            expect(twigTargets(contextFor('src/module/acme/page/order/sw-order-detail.html.twig'))).toEqual(['sw-order-detail']);
        });

        /** @characterization */
        it('takes a register in a folder named like a core component as a component of the extension', () => {
            write('src/module/acme/component/sw-acme-card/index.ts', "import template from './sw-acme-card.html.twig';\nexport default { template };");

            expect(templateOwner(contextFor('src/module/acme/component/sw-acme-card/sw-acme-card.html.twig')).ownComponent).toBe(true);
        });

        /** @characterization */
        it('keeps the file and folder name for a registration through a function of the extension', () => {
            write('src/module/acme/page/sw-product-list/index.ts', "import template from './sw-product-list.html.twig';\nexport default { template };");

            expect(twigTargets(contextFor('src/module/acme/page/sw-product-list/sw-product-list.html.twig'))).toEqual(['sw-product-list']);
        });
    });

    it('falls back to core component file and folder names', () => {
        expect(twigTargets(contextFor('sw-product-detail/sw-product-detail-base.html.twig'))).toEqual([
            'sw-product-detail-base',
            'sw-product-detail',
        ]);
        expect(twigTargets(contextFor('acme/acme-list.html.twig'))).toEqual([]);
    });
});
