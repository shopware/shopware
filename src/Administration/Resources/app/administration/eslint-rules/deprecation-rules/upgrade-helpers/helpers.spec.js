/**
 * @sw-package framework
 */

describe("component-tags", () => {
    const { RuleTester } = require('eslint');
    const { readComponentCall, elementName, findAttribute, attributeRemovalRange, walk } = require('./helpers');

    const callRule = {
        meta: { type: 'problem', schema: [] },
        create(context) {
            return {
                CallExpression(node) {
                    const call = readComponentCall(node);

                    if (call) {
                        context.report({ node, message: `${call.method}:${call.name}:${call.target}:${call.options?.type ?? 'none'}` });
                    }
                },
            };
        },
    };

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('component-tags (calls)', callRule, {
        valid: [
            { name: 'ignores other calls', code: "Other.override('sw-x', {});" },
            { name: 'ignores computed members', code: "Component['override']('sw-x', {});" },
        ],
        invalid: [
            {
                name: 'reads override calls',
                code: "Shopware.Component.override('sw-order-list', {});",
                errors: [{ message: 'override:sw-order-list:sw-order-list:ObjectExpression' }],
            },
            {
                name: 'reads extend calls with the base as target',
                code: "Component.extend('acme-list', 'sw-order-list', {});",
                errors: [{ message: 'extend:acme-list:sw-order-list:ObjectExpression' }],
            },
            {
                name: 'reads lazy overrides without options object',
                code: "Component.override('sw-order-list', () => import('./x'));",
                errors: [{ message: 'override:sw-order-list:sw-order-list:ArrowFunctionExpression' }],
            },
            {
                name: 'reads build calls',
                code: "Component.build('sw-order-list');",
                errors: [{ message: 'build:sw-order-list:sw-order-list:none' }],
            },
        ],
    });

    const attributeRule = {
        meta: { type: 'problem', fixable: 'code', schema: [] },
        create(context) {
            return context.sourceCode.parserServices.defineTemplateBodyVisitor({
                VElement(node) {
                    if (elementName(node) !== 'sw-popover') {
                        return;
                    }

                    const attribute = findAttribute(node, 'resize-width');

                    if (attribute) {
                        context.report({
                            node: attribute,
                            message: 'found',
                            fix: (fixer) => fixer.removeRange(attributeRemovalRange(context.sourceCode, attribute)),
                        });
                    }
                },
            });
        },
    };

    new RuleTester({ languageOptions: { parser: require('vue-eslint-parser'), ecmaVersion: 2022 } }).run('component-tags (template)', attributeRule, {
        valid: [{ name: 'ignores elements without the attribute', code: '<template><sw-popover /></template>' }],
        invalid: [
            {
                name: 'finds bound kebab-case attributes and removes them with their whitespace',
                code: '<template><sw-popover :resize-width="true" /></template>',
                output: '<template><sw-popover /></template>',
                errors: [{ message: 'found' }],
            },
            {
                name: 'finds static camelCase attributes on PascalCase tags',
                code: '<template><SwPopover resizeWidth /></template>',
                output: '<template><SwPopover /></template>',
                errors: [{ message: 'found' }],
            },
        ],
    });

    describe('component-tags walk', () => {
        it('visits nested nodes but not parent links', () => {
            const child = { type: 'Child' };
            const root = { type: 'Root', body: [child], parent: { type: 'Parent' } };
            const visited = [];

            walk(root, (node) => visited.push(node.type));

            expect(visited).toEqual(['Root', 'Child']);
        });
    });
});

describe("global-calls", () => {
    const { RuleTester } = require('eslint');
    const { shopwareAliases, memberPath, serviceCall } = require('./helpers');

    const rule = {
        meta: { type: 'problem', schema: [] },
        create(context) {
            let aliases = new Map();

            return {
                Program(node) {
                    aliases = shopwareAliases(node);
                },
                'ExpressionStatement > CallExpression'(node) {
                    const call = serviceCall(node, aliases);

                    context.report({ node, message: call ? `service:${call.service}.${call.method}` : `path:${memberPath(node.callee, aliases)}` });
                },
            };
        },
    };

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('global-calls', rule, {
        valid: [],
        invalid: [
            {
                name: 'resolves services on this, Shopware.Service and injected identifiers',
                code: [
                    'this.mailService.send();',
                    "Shopware.Service('mailService').send();",
                    'mailService.send();',
                ].join('\n'),
                errors: [{ message: 'service:mailService.send' }, { message: 'service:mailService.send' }, { message: 'service:mailService.send' }],
            },
            {
                name: 'resolves destructured Service',
                code: "const { Service } = Shopware; Service('orderService').toggle();",
                errors: [{ message: 'service:orderService.toggle' }],
            },
            {
                name: 'resolves global paths through aliases',
                code: "const { State } = Shopware; const Store = Shopware.Store; State.get('x'); Store.get('y'); Shopware.State.commit('a');",
                errors: [
                    { message: 'path:Shopware.State.get' },
                    { message: 'path:Shopware.Store.get' },
                    { message: 'path:Shopware.State.commit' },
                ],
            },
        ],
    });
});

describe("member-usage", () => {
    const { RuleTester } = require('eslint');
    const { declaredMembers, thisMemberName, destructuredThisMembers, templateMemberReferences } = require('./helpers');

    const declaredRule = {
        meta: { type: 'problem', schema: [] },
        create(context) {
            return {
                'ExportDefaultDeclaration > ObjectExpression'(node) {
                    const names = declaredMembers(node).map(({ kind, name }) => `${kind}.${name}`);

                    context.report({ node, message: names.join(' ') });
                },
                MemberExpression(node) {
                    const name = thisMemberName(node);

                    if (name) {
                        context.report({ node, message: `this.${name}` });
                    }
                },
                VariableDeclarator(node) {
                    destructuredThisMembers(node).forEach(({ name }) => context.report({ node, message: `destructured.${name}` }));
                },
            };
        },
    };

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('member-usage (script)', declaredRule, {
        valid: [],
        invalid: [
            {
                name: 'lists the members of every option kind',
                code: [
                    'export default {',
                    "    inject: ['repositoryFactory'],",
                    '    props: { value: String },',
                    "    emits: ['change'],",
                    '    data() { const x = 1; return { isLoading: false }; },',
                    '    provide() { return { swOrderDetailOnLoadingChange: () => {} }; },',
                    '    computed: { total() { return 1; } },',
                    "    watch: { 'order.id'() {} },",
                    '    methods: { onSave() {} },',
                    '};',
                ].join('\n'),
                errors: [
                    {
                        message:
                            'inject.repositoryFactory props.value emits.change data.isLoading provide.swOrderDetailOnLoadingChange ' +
                            'computed.total watch.order.id methods.onSave',
                    },
                ],
            },
            {
                name: 'finds this accesses and destructuring',
                code: "const { isLoading, total: sum } = this; this.isEditing = true; this['config'];",
                errors: [
                    { message: 'destructured.isLoading' },
                    { message: 'destructured.total' },
                    { message: 'this.isEditing' },
                    { message: 'this.config' },
                ],
            },
        ],
    });

    const templateRule = {
        meta: { type: 'problem', schema: [] },
        create(context) {
            return context.sourceCode.parserServices.defineTemplateBodyVisitor({
                VExpressionContainer(node) {
                    templateMemberReferences(node).forEach((identifier) => context.report({ node: identifier, message: identifier.name }));
                },
            });
        },
    };

    new RuleTester({ languageOptions: { parser: require('vue-eslint-parser'), ecmaVersion: 2022 } }).run('member-usage (template)', templateRule, {
        valid: [],
        invalid: [
            {
                name: 'reports instance members but not v-for or slot variables',
                code: [
                    '<template>',
                    '    <div v-for="item in items" :key="item.id">{{ dateFilter(item.createdAt) }}</div>',
                    '    <sw-grid><template #column="{ row }">{{ row.name }} {{ isLoading }}</template></sw-grid>',
                    '</template>',
                ].join('\n'),
                errors: [{ message: 'items' }, { message: 'dateFilter' }, { message: 'isLoading' }],
            },
        ],
    });
});

describe("override-target", () => {
    const { RuleTester } = require('eslint');
    const { targetAt, fileTargets } = require('./helpers');

    const rule = {
        meta: { type: 'problem', schema: [] },
        create(context) {
            return {
                'Program:exit'() {
                    context.report({ loc: { line: 1, column: 0 }, message: `file:${fileTargets(context).join(',') || 'none'}` });
                },
                MemberExpression(node) {
                    if (node.object.type === 'ThisExpression' && node.property.name === 'probe') {
                        context.report({ node, message: `at:${targetAt(context, node) ?? 'none'}` });
                    }
                },
            };
        },
    };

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
                name: 'has no target in a plugin folder',
                filename: '/plugin/src/component/acme-list/index.js',
                code: 'export default { methods: { a() { this.probe(); } } };',
                errors: [{ message: 'file:none' }, { message: 'at:none' }],
            },
        ],
    });
});

describe("override-templates", () => {
    const fs = require('fs');
    const os = require('os');
    const path = require('path');
    const { Linter } = require('eslint');
    const { importingScripts, templateTargets, scriptsDeclare, templateReads, appendMember } = require('./helpers');

    describe('override-templates', () => {
        let directory;

        const contextFor = (file) => ({ physicalFilename: path.join(directory, file) });
        const write = (file, content) => {
            fs.mkdirSync(path.dirname(path.join(directory, file)), { recursive: true });
            fs.writeFileSync(path.join(directory, file), content);
        };

        beforeEach(() => {
            directory = fs.mkdtempSync(path.join(os.tmpdir(), 'sw-override-templates-'));
        });

        afterEach(() => {
            fs.rmSync(directory, { recursive: true, force: true });
        });

        it('finds every script in the folder that imports the template, not only index.js', () => {
            write('page/sw-order-list.js', "import template from './sw-order-list.html.twig';\nShopware.Component.override('sw-order-list', { template });");
            write('page/sw-order-list.spec.js', "import template from './sw-order-list.html.twig';");
            write('page/other.js', "import template from './other.html.twig';");

            expect(importingScripts(contextFor('page/sw-order-list.html.twig')).map(({ file }) => path.basename(file))).toEqual(['sw-order-list.js']);
            expect(templateTargets(contextFor('page/sw-order-list.html.twig'))).toEqual(['sw-order-list']);
        });

        it('takes the target from the importing script', () => {
            write('acme/acme-order-list.ts', "import template from './acme-order-list.html.twig';\nComponent.extend('acme-order-list', 'sw-order-list', { template });");
            write('own/sw-order-list.js', "import template from './sw-order-list.html.twig';\nComponent.register('acme-own', { template });");
            write('extension/sw-order-list/index.js', "import template from './sw-order-list.html.twig';\nexport default { template };");

            expect(templateTargets(contextFor('acme/acme-order-list.html.twig'))).toEqual(['sw-order-list']);
            expect(templateTargets(contextFor('own/sw-order-list.html.twig'))).toEqual([]);
            expect(templateTargets(contextFor('extension/sw-order-list/sw-order-list.html.twig'))).toEqual(['sw-order-list']);
        });

        it('falls back to twigTargets() without importing script', () => {
            expect(importingScripts(contextFor('missing/sw-order-list.html.twig'))).toEqual([]);
            expect(templateTargets(contextFor('missing/sw-order-list.html.twig'))).toEqual(['sw-order-list']);
        });

        it('finds members a script declares', () => {
            const scripts = [{ source: "methods: {\n    async getDelivery(order) {\n        return null;\n    },\n    other: () => this.transaction(order),\n}" }];

            expect(scriptsDeclare(scripts, 'getDelivery')).toBe(true);
            expect(scriptsDeclare(scripts, 'other')).toBe(true);
            expect(scriptsDeclare(scripts, 'transaction')).toBe(false);
        });

        it('reads template names outside of comments only', () => {
            expect(templateReads('{{ dateFilter(item.createdAt) }}', 'dateFilter')).toBe(true);
            expect(templateReads('{# dateFilter #}<!-- dateFilter -->{{ item.dateFilter }}', 'dateFilter')).toBe(false);
        });

        describe('appendMember', () => {
            const append = (code, options) => {
                const linter = new Linter();
                const rule = {
                    meta: { fixable: 'code' },
                    create: (context) => ({
                        'Program > ExpressionStatement > ObjectExpression'(node) {
                            context.report({ node, message: 'append', fix: appendMember(context.sourceCode, node, (unit) => ['acme() {', `${unit}return 1;`, '}'], options) });
                        },
                    }),
                };

                const [{ fix }] = linter.verify(code, [{ plugins: { test: { rules: { append: rule } } }, rules: { 'test/append': 'error' } }]);

                return `${code.slice(0, fix.range[0])}${fix.text}${code.slice(fix.range[1])}`;
            };

            it('keeps the indentation and a trailing comma', () => {
                expect(append('({\n\tfoo: 1,\n});', { blankLine: true })).toBe('({\n\tfoo: 1,\n\n\tacme() {\n\t\treturn 1;\n\t},\n});');
            });

            it('adds no trailing comma where there was none', () => {
                expect(append('({\n    foo: 1\n});')).toBe('({\n    foo: 1,\n    acme() {\n        return 1;\n    }\n});');
            });

            it('keeps a comment at the end of the last member line', () => {
                expect(append('({\n    foo: 1, // keep\n});')).toBe('({\n    foo: 1, // keep\n    acme() {\n        return 1;\n    },\n});');
            });

            it('fills an empty object', () => {
                expect(append('({});')).toBe('({\n    acme() {\n        return 1;\n    },\n});');
            });
        });
    });
});

describe("todo-comment", () => {
    const { RuleTester } = require('eslint');
    const { reportTodo, todoTag, wrapComment } = require('./helpers');

    const scriptRule = {
        meta: { type: 'problem', fixable: 'code', schema: [] },
        create(context) {
            const seen = new Set();

            return {
                Identifier(node) {
                    if (node.name === 'oldApi') {
                        reportTodo(context, { id: 'test', message: 'oldApi is removed. Use newApi.', range: node.range, scope: 'script', seen });
                    }

                    if (node.name === 'oddApi') {
                        reportTodo(context, { id: 'test', message: 'x\rconsole.log(1)\u2028y is removed.', range: node.range, scope: 'script', seen });
                    }
                },
            };
        },
    };

    const templateRule = {
        meta: { type: 'problem', fixable: 'code', schema: [] },
        create(context) {
            return context.sourceCode.parserServices.defineTemplateBodyVisitor({
                VElement(node) {
                    if (node.name === 'sw-old') {
                        reportTodo(context, { id: 'test', message: 'sw-old is removed.', range: node.range, scope: 'template' });
                    }
                },
            });
        },
    };

    const MESSAGE = 'oldApi is removed. Use newApi.';
    const TODO = '// TODO Codemod(6.8, test): oldApi is removed. Use newApi.';

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('todo-comment (script)', scriptRule, {
        valid: [{ name: 'ignores other code', code: 'newApi();' }],
        invalid: [
            {
                name: 'writes the TODO above the finding with its indentation',
                code: 'function run() {\n    oldApi();\n}',
                output: `function run() {\n    ${TODO}\n    oldApi();\n}`,
                errors: [{ message: MESSAGE }],
            },
            {
                name: 'reports without a fix when the TODO is already there',
                code: `function run() {\n    ${TODO}\n    oldApi();\n}`,
                output: null,
                errors: [{ message: MESSAGE }],
            },
            {
                name: 'finds the TODO in a block of comments above',
                code: `${TODO}\n// TODO Codemod(6.8, other): something else.\noldApi();`,
                output: null,
                errors: [{ message: MESSAGE }],
            },
            {
                name: 'keeps a message with line terminators in the comment',
                code: 'oddApi();',
                output: '// TODO Codemod(6.8, test): x console.log(1) y is removed.\noddApi();',
                errors: [{ message: 'x\rconsole.log(1)\u2028y is removed.' }],
            },
            {
                name: 'reports without a fix when the TODO of a message with line terminators is already there',
                code: '// TODO Codemod(6.8, test): x console.log(1) y is removed.\noddApi();',
                output: null,
                errors: [{ message: 'x\rconsole.log(1)\u2028y is removed.' }],
            },
            {
                name: 'writes one TODO for several findings with the same text on one line',
                code: 'oldApi(oldApi);',
                output: `${TODO}\noldApi(oldApi);`,
                errors: [{ message: MESSAGE }],
            },
            {
                name: 'does not split a multi-line template literal',
                code: 'const text = `first\n${oldApi}`;',
                output: null,
                errors: [{ message: MESSAGE }],
            },
            {
                name: 'does not split a multi-line block comment',
                code: '/* start\n */ oldApi();',
                output: null,
                errors: [{ message: MESSAGE }],
            },
        ],
    });

    const vueTester = new RuleTester({ languageOptions: { parser: require('vue-eslint-parser'), ecmaVersion: 2022 } });

    vueTester.run('todo-comment (template)', templateRule, {
        valid: [{ name: 'ignores other elements', filename: 'test.html.twig', code: '<template><sw-new /></template>' }],
        invalid: [
            {
                name: 'writes a Twig comment in .html.twig files',
                filename: 'test.html.twig',
                code: '<template>\n{% block test %}\n    <sw-old />\n{% endblock %}\n</template>',
                output: '<template>\n{% block test %}\n    {# TODO Codemod(6.8, test): sw-old is removed. #}\n    <sw-old />\n{% endblock %}\n</template>',
                errors: [{ message: 'sw-old is removed.' }],
            },
            {
                name: 'writes an HTML comment in .vue files',
                filename: 'test.vue',
                code: '<template>\n    <sw-old />\n</template>',
                output: '<template>\n    <!-- TODO Codemod(6.8, test): sw-old is removed. -->\n    <sw-old />\n</template>',
                errors: [{ message: 'sw-old is removed.' }],
            },
            {
                name: 'reports without a fix when the Twig TODO is already there',
                filename: 'test.html.twig',
                code: '<template>\n    {# TODO Codemod(6.8, test): sw-old is removed. #}\n    <sw-old />\n</template>',
                output: null,
                errors: [{ message: 'sw-old is removed.' }],
            },
            {
                name: 'writes the TODO above a multi-line start tag that ends on the line of the finding',
                filename: 'test.vue',
                code: '<template>\n    <a\n        href="#"\n    ><sw-old /></a>\n</template>',
                output: '<template>\n    <!-- TODO Codemod(6.8, test): sw-old is removed. -->\n    <a\n        href="#"\n    ><sw-old /></a>\n</template>',
                errors: [{ message: 'sw-old is removed.' }],
            },
            {
                name: 'writes the TODO above the outermost of nested multi-line start tags',
                filename: 'test.html.twig',
                code: '<template>\n<div\n    class="acme"\n><a\n    href="#"\n><sw-old /></a></div>\n</template>',
                output: '<template>\n{# TODO Codemod(6.8, test): sw-old is removed. #}\n<div\n    class="acme"\n><a\n    href="#"\n><sw-old /></a></div>\n</template>',
                errors: [{ message: 'sw-old is removed.' }],
            },
            {
                name: 'reports without a fix when the TODO is already above the multi-line start tag',
                filename: 'test.html.twig',
                code: '<template>\n{# TODO Codemod(6.8, test): sw-old is removed. #}\n<a\n    href="#"\n><sw-old /></a>\n</template>',
                output: null,
                errors: [{ message: 'sw-old is removed.' }],
            },
        ],
    });

    describe('todo-comment helpers', () => {
        it('builds the tag from id and version', () => {
            expect(todoTag('vuex-state')).toBe('TODO Codemod(6.8, vuex-state)');
            expect(todoTag('vuex-state', '6.9')).toBe('TODO Codemod(6.9, vuex-state)');
        });

        it('keeps comment terminators out of the comment text', () => {
            expect(wrapComment('vue', 'use --with')).toBe('<!-- use - -with -->');
            expect(wrapComment('twig', 'a #} b')).toBe('{# a # } b #}');
            expect(wrapComment('script', 'a\nb')).toBe('// a b');
            expect(wrapComment('script', 'a\r\nb\rc\u2028d\u2029e')).toBe('// a b c d e');
        });
    });
});

describe("twig-helpers", () => {
    const fs = require('fs');
    const os = require('os');
    const path = require('path');
    const { findBlocks } = require('./helpers');
    const { twigTargets, templateOwner } = require('./helpers');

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

        it('falls back to core component file and folder names', () => {
            expect(twigTargets(contextFor('sw-product-detail/sw-product-detail-base.html.twig'))).toEqual([
                'sw-product-detail-base',
                'sw-product-detail',
            ]);
            expect(twigTargets(contextFor('acme/acme-list.html.twig'))).toEqual([]);
        });
    });
});

describe("twig-interpolations", () => {
    const { Linter } = require('eslint');
    const { twigInterpolations, locOf } = require('./helpers');

    /** The interpolations of every text node of a template, as ESLint sees them in an `.html.twig` file. */
    function collect(code, filename = 'acme.html.twig') {
        const found = [];
        const rule = {
            create: (context) => context.sourceCode.parserServices.defineTemplateBodyVisitor({
                VText(node) {
                    twigInterpolations(context.sourceCode, node).forEach((interpolation) => {
                        found.push({ ...interpolation, sourceCode: context.sourceCode });
                    });
                },
            }),
        };

        new Linter({ cwd: '/' }).verify(code, [{
            files: ['**/*.twig', '**/*.vue'],
            languageOptions: { parser: require('vue-eslint-parser'), ecmaVersion: 2022 },
            plugins: { test: { rules: { collect: rule } } },
            rules: { 'test/collect': 'error' },
        }], { filename: `/plugin/${filename}` });

        return found;
    }

    describe('twig-interpolations', () => {
        it('parses {{ … }} in .html.twig templates with ranges in the linted source', () => {
            const code = "<template>\n{% block acme %}\n    <span>{{ dateFilter(item.createdAt, { month: '2-digit' }) }}</span>\n{% endblock %}\n</template>";
            const [interpolation] = collect(code);

            expect(interpolation.sourceCode.getText(interpolation.expression)).toBe("dateFilter(item.createdAt, { month: '2-digit' })");
            expect(interpolation.references.map(({ name }) => name)).toEqual(['dateFilter', 'item']);
            expect(locOf(interpolation.sourceCode, interpolation.expression).start).toEqual({ line: 3, column: 13 });
        });

        it('skips Twig comments and the variables of slot scopes', () => {
            const code = '<template>\n{# {{ hidden }} #}\n<template #column="{ item }">{{ item.name }} {{ label }}</template>\n</template>';
            const found = collect(code);

            expect(found.map(({ sourceCode, expression }) => sourceCode.getText(expression))).toEqual(['item.name', 'label']);
            expect(found.flatMap(({ references }) => references.map(({ name }) => name))).toEqual(['label']);
        });

        it('finds nothing in .vue files, where ESLint parses {{ … }} itself', () => {
            expect(collect('<template><span>{{ label }}</span></template>', 'acme.vue')).toEqual([]);
        });
    });
});
