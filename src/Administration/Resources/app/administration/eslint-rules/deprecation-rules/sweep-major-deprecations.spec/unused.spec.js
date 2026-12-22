/**
 * @sw-package framework
 */

const { RuleTester } = require('eslint');
const rule = require('../sweep-major-deprecations');

const options = [{ version: 'v6.8.0', removeUnused: true }];

new RuleTester({
    languageOptions: {
        ecmaVersion: 2022,
        sourceType: 'module',
    },
}).run('sweep-major-deprecations (unused declarations)', rule, {
    valid: [
        {
            name: 'unused declarations stay without the option',
            options: [{ version: 'v6.8.0' }],
            code: "import { deprecations } from './helper';\nconst props = {};",
        },
        {
            name: 'a declaration whose initialiser calls something',
            options,
            code: 'const wrapper = mount();',
        },
        {
            name: 'an exported declaration',
            options,
            code: 'export const props = {};\nexport function load() {}',
        },
        {
            name: 'a declaration kept unused on purpose',
            options,
            code: '// eslint-disable-next-line no-unused-vars\nconst props = {};',
        },
        {
            name: 'a file that keeps unused declarations on purpose',
            options,
            code: '/* eslint-disable no-unused-vars */\nconst props = {};',
        },
        {
            name: 'a variable assigned later',
            options,
            code: 'let count = 0;\ncount = 1;',
        },
        {
            name: 'a destructuring with a rest, whose content depends on the other names',
            options,
            code: 'const { Criteria, ...rest } = Shopware.Data;\nload(rest);',
        },
        {
            name: 'a destructuring of a call',
            options,
            code: 'const { Criteria } = load();',
        },
    ],

    invalid: [
        {
            name: 'an import the removed tests used',
            options,
            code: "import { deprecations } from './helper';\nimport load from './load';\n\nload();\n",
            output: "import load from './load';\n\nload();\n",
            errors: [{ messageId: 'unusedDeclaration', data: { name: 'deprecations' } }],
        },
        {
            name: 'one specifier of an import',
            options,
            code: "import Default, { deprecations, load } from './helper';\n\nload(Default);\n",
            output: "import Default, { load } from './helper';\n\nload(Default);\n",
            errors: [{ messageId: 'unusedDeclaration' }],
        },
        {
            name: 'a local constant with a pure initialiser',
            options,
            code: 'function load() {\n    const usesOwnGetConfig = this.getConfig !== undefined;\n    return 1;\n}\nload();\n',
            output: 'function load() {\n    return 1;\n}\nload();\n',
            errors: [{ messageId: 'unusedDeclaration', data: { name: 'usesOwnGetConfig' } }],
        },
        {
            name: 'a name a destructuring takes',
            options,
            code: 'const { Criteria, Mixin } = Shopware;\n\nMixin.getByName();\n',
            output: 'const { Mixin } = Shopware;\n\nMixin.getByName();\n',
            errors: [{ messageId: 'unusedDeclaration', data: { name: 'Criteria' } }],
        },
        {
            name: 'a name a destructuring over lines takes',
            options,
            code: 'const {\n    Criteria,\n    Mixin,\n} = Shopware;\n\nMixin.getByName();\n',
            output: 'const {\n    Mixin,\n} = Shopware;\n\nMixin.getByName();\n',
            errors: [{ messageId: 'unusedDeclaration', data: { name: 'Criteria' } }],
        },
        {
            name: 'a destructuring nothing uses',
            options,
            code: 'const { Criteria, Defaults } = Shopware.Data;\n\nrun();\n',
            output: 'run();\n',
            errors: [{ messageId: 'unusedDeclaration', data: { name: 'Criteria`, `Defaults' } }],
        },
        {
            name: 'the first import goes, the package comment of the file stays',
            options,
            code: "/**\n * @sw-package framework\n */\nimport { email } from './validation';\nimport load from './load';\n\nload();\n",
            output: "/**\n * @sw-package framework\n */\nimport load from './load';\n\nload();\n",
            errors: [{ messageId: 'unusedDeclaration', data: { name: 'email' } }],
        },
        {
            name: 'a function only it called itself',
            options,
            code: 'run();\n\nfunction retry(count) {\n    return count > 0 ? retry(count - 1) : 0;\n}\n',
            output: 'run();\n',
            errors: [{ messageId: 'unusedDeclaration', data: { name: 'retry' } }],
        },
    ],
});

new RuleTester({
    languageOptions: { parser: require('@typescript-eslint/parser'), ecmaVersion: 2022, sourceType: 'module' },
}).run('sweep-major-deprecations (unused TypeScript declarations)', rule, {
    valid: [
        {
            name: 'an import used as a type only',
            options,
            code: "import type { Wrapper } from './helper';\nexport let wrapper: Wrapper;",
        },
        {
            name: 'an exported type',
            options,
            code: "export type Order = EntitySchema.Entity<'order'>;",
        },
        {
            name: 'an interface that augments a global type',
            options,
            code: 'declare global {\n    interface Window {\n        sweep: string;\n    }\n}\n\nexport const a = 1;\n',
        },
    ],
    invalid: [
        {
            name: 'a type import nothing uses',
            options,
            code: "import type { Wrapper } from './helper';\nexport const a = 1;\n",
            output: 'export const a = 1;\n',
            errors: [{ messageId: 'unusedDeclaration' }],
        },
        {
            name: 'a type alias nothing uses',
            options,
            code: "type Order = EntitySchema.Entity<'order'>;\n\nexport const a = 1;\n",
            output: 'export const a = 1;\n',
            errors: [{ messageId: 'unusedDeclaration', data: { name: 'Order' } }],
        },
        {
            name: 'an interface only it refers to',
            options,
            code: 'interface Tree {\n    children: Tree[];\n}\n\nexport const a = 1;\n',
            output: 'export const a = 1;\n',
            errors: [{ messageId: 'unusedDeclaration', data: { name: 'Tree' } }],
        },
    ],
});
