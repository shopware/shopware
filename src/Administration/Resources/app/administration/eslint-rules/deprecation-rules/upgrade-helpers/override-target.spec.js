/**
 * @sw-package framework
 */

const fs = require('fs');
const os = require('os');
const path = require('path');
const { RuleTester } = require('eslint');
const { targetsAt, fileTargets } = require('./override-target');

const plugin = fs.mkdtempSync(path.join(os.tmpdir(), 'sw-override-target-'));

function write(file, content) {
    fs.mkdirSync(path.dirname(path.join(plugin, file)), { recursive: true });
    fs.writeFileSync(path.join(plugin, file), content);

    return path.join(plugin, file);
}

write('src/main.ts', "import './module/acme';");
write(
    'src/module/acme/index.ts',
    [
        "Shopware.Component.extend('acme-entity-listing', 'sw-entity-listing', () => import('./component/acme-entity-listing'));",
        "Shopware.Component.override('sw-order-detail', () => import('./page/order/detail'));",
        "Shopware.Component.register('sw-acme-card', () => import('./component/sw-acme-card'));",
        "componentOverride('sw-product-list', () => import('./page/sw-product-list'));",
        "Shopware.Component.extend('acme-importer', 'sw-import-export-importer', () => import('./view/profiles'));",
        "Shopware.Component.extend('acme-exporter', 'sw-import-export-exporter', () => import('./view/profiles'));",
    ].join('\n'),
);
write('src/module/acme-cms/index.ts', [
    'const { register, extend } = Shopware.Component;',
    "register('acme-rule-config', () => import('./component/acme-rule-config'));",
    "extend('acme-rule-select', 'sw-select-rule-create', // @ts-expect-error",
    "    () => import('./component/acme-rule-select'));",
].join('\n'));

const OPTIONS = 'export default { methods: { a() { this.probe(); } } };';


const rule = {
    meta: { type: 'problem', schema: [] },
    create(context) {
        return {
            'Program:exit'() {
                context.report({ loc: { line: 1, column: 0 }, message: `file:${fileTargets(context).join(',') || 'none'}` });
            },
            MemberExpression(node) {
                if (node.object.type === 'ThisExpression' && node.property.name === 'probe') {
                    context.report({ node, message: `at:${targetsAt(context, node).join(',') || 'none'}` });
                }
            },
        };
    },
};

describe('override-target', () => {
    afterAll(() => {
        fs.rmSync(plugin, { recursive: true, force: true });
    });

    new RuleTester({
        languageOptions: { parser: require('@typescript-eslint/parser'), ecmaVersion: 2022, sourceType: 'module' },
    }).run('override-target', rule, {
        valid: [],
        invalid: [
            {
                name: 'finds the target of an override in the same file',
                code: "Shopware.Component.override('sw-order-list', { computed: { a() { return this.probe; } } });",
                errors: [{ message: 'file:sw-order-list' }, { message: 'at:sw-order-list' }],
            },
            {
                name: 'tells several overrides and extensions in one file apart',
                code: [
                    "Component.override('sw-a', { methods: { a() { this.probe(); } } });",
                    "Component.extend('acme-b', 'sw-b', { methods: { b() { this.probe(); } } });",
                ].join('\n'),
                errors: [{ message: 'file:sw-a,sw-b' }, { message: 'at:sw-a' }, { message: 'at:sw-b' }],
            },
            {
                name: 'falls back to a core component folder name for export default',
                filename: '/plugin/src/extension/sw-order-list/index.js',
                code: 'export default { methods: { a() { this.probe(); } } };',
                errors: [{ message: 'file:sw-order-list' }, { message: 'at:sw-order-list' }],
            },
            {
                name: 'unwraps wrapComponentConfig and TypeScript casts',
                filename: '/plugin/src/extension/sw-order-list/index.ts',
                code: 'export default Shopware.Component.wrapComponentConfig({ methods: { a() { this.probe(); } } }) as never;',
                errors: [{ message: 'file:sw-order-list' }, { message: 'at:sw-order-list' }],
            },
            {
                name: 'follows a lazy extend in a folder above to a folder named after the new component',
                filename: write('src/module/acme/component/acme-entity-listing/index.ts', OPTIONS),
                code: OPTIONS,
                errors: [{ message: 'file:sw-entity-listing' }, { message: 'at:sw-entity-listing' }],
            },
            {
                name: 'follows a lazy override two folders up',
                filename: write('src/module/acme/page/order/detail.ts', OPTIONS),
                code: OPTIONS,
                errors: [{ message: 'file:sw-order-detail' }, { message: 'at:sw-order-detail' }],
            },
            {
                name: 'takes a lazy register in a folder named like a core component as a component of the extension',
                filename: write('src/module/acme/component/sw-acme-card/index.ts', OPTIONS),
                code: OPTIONS,
                errors: [{ message: 'file:none' }, { message: 'at:none' }],
            },
            {
                name: 'keeps the folder name for a registration through a function of the extension',
                filename: write('src/module/acme/page/sw-product-list/index.ts', OPTIONS),
                code: OPTIONS,
                errors: [{ message: 'file:sw-product-list' }, { message: 'at:sw-product-list' }],
            },
            /**
             * Options that two lazy calls register belonged only to the first one.
             * @regression
             * @see https://github.com/shopware/shopware/issues/22817
             */
            {
                name: 'gives options that two lazy calls register both targets',
                filename: write('src/module/acme/view/profiles.js', OPTIONS),
                code: OPTIONS,
                errors: [
                    { message: 'file:sw-import-export-importer,sw-import-export-exporter' },
                    { message: 'at:sw-import-export-importer,sw-import-export-exporter' },
                ],
            },
            /**
             * Calls through names destructured from Component and lazy calls with a comment between the arguments
             * were not read.
             * @regression
             * @see https://github.com/shopware/shopware/issues/22817
             */
            {
                name: 'follows a lazy extend through a destructured name with a comment between the arguments',
                filename: write('src/module/acme-cms/component/acme-rule-select/index.ts', OPTIONS),
                code: OPTIONS,
                errors: [{ message: 'file:sw-select-rule-create' }, { message: 'at:sw-select-rule-create' }],
            },
            /**
             * @regression
             * @see https://github.com/shopware/shopware/issues/22817
             */
            {
                name: 'finds an override through a name destructured from Component',
                code: [
                    'const { override } = Shopware.Component;',
                    "override('sw-order-list', { methods: { a() { this.probe(); } } });",
                ].join('\n'),
                errors: [{ message: 'file:sw-order-list' }, { message: 'at:sw-order-list' }],
            },
            {
                name: 'has no target in a plugin folder',
                filename: '/plugin/src/component/acme-list/index.js',
                code: 'export default { methods: { a() { this.probe(); } } };',
                errors: [{ message: 'file:none' }, { message: 'at:none' }],
            },
        ],
    });
});
