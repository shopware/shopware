const { RuleTester } = require('eslint');
const rule = require('./silence-callback-shape');

const ruleTester = new RuleTester({
    languageOptions: {
        ecmaVersion: 2022,
        sourceType: 'module',
    },
});

ruleTester.run('silence-callback-shape', rule, {
    valid: [
        {
            name: 'a block body whose result is unused',
            code: "Shopware.Feature.silence('V6_8_0_0', () => { this.oldMethod(); });",
        },
        {
            name: 'an expression body whose result is used',
            code: "const repository = Shopware.Feature.silence('V6_8_0_0', () => this.productRepository);",
        },
        {
            name: 'an expression body whose result is returned',
            code: "function read() { return Shopware.Feature.silence('V6_8_0_0', () => this.ruleFilter); }",
        },
        {
            name: 'a flag spelled like the version',
            code: "Shopware.Feature.silence('v6.8.0.0', () => { this.oldMethod(); });",
        },
        {
            name: 'Feature imported directly',
            code: "Feature.silence('V6_9_0_0', () => { oldFunction(); });",
        },
        {
            name: 'a function expression as callback',
            code: "Shopware.Feature.silence('V6_8_0_0', function () { oldFunction(); });",
        },
        {
            name: 'a silence() of something other than Feature',
            code: 'logger.silence(flag, callback);',
        },
    ],
    invalid: [
        {
            name: 'an expression body whose result is unused',
            code: "Shopware.Feature.silence('V6_8_0_0', () => this.initModuleLocales());",
            output: "Shopware.Feature.silence('V6_8_0_0', () => { this.initModuleLocales(); });",
            errors: [{ messageId: 'expressionBody' }],
        },
        {
            name: 'a parenthesized expression body whose result is unused',
            code: "Shopware.Feature.silence('V6_8_0_0', () => ({ value: this.oldMethod() }));",
            output: "Shopware.Feature.silence('V6_8_0_0', () => { ({ value: this.oldMethod() }); });",
            errors: [{ messageId: 'expressionBody' }],
        },
        {
            name: 'a multi-line expression body whose result is unused',
            code: "Shopware.Feature.silence('V6_8_0_0', () =>\n    registerMiddleware(factory),\n);",
            output: "Shopware.Feature.silence('V6_8_0_0', () => { registerMiddleware(factory); },\n);",
            errors: [{ messageId: 'expressionBody', line: 2 }],
        },
        {
            name: 'a function expression body whose result is unused, which stays an expression',
            code: "Shopware.Feature.silence('V6_8_0_0', () => function () {}.call(this));",
            output: "Shopware.Feature.silence('V6_8_0_0', () => { (function () {}.call(this)); });",
            errors: [{ messageId: 'expressionBody' }],
        },
        {
            name: 'a class expression body whose result is unused, which stays an expression',
            code: "Shopware.Feature.silence('V6_8_0_0', () => class extends OldBase {});",
            output: "Shopware.Feature.silence('V6_8_0_0', () => { (class extends OldBase {}); });",
            errors: [{ messageId: 'expressionBody' }],
        },
        {
            name: 'a flag held in a variable',
            code: 'Shopware.Feature.silence(majorFlag, () => { this.oldMethod(); });',
            errors: [{ messageId: 'flag' }],
        },
        {
            name: 'a flag that is no major',
            code: "Shopware.Feature.silence('V6_8_0', () => { this.oldMethod(); });",
            errors: [{ messageId: 'flag' }],
        },
        {
            name: 'a flag of a feature instead of a major',
            code: "Shopware.Feature.silence('ADMIN_DEPRECATION_SILENCE', () => { this.oldMethod(); });",
            errors: [{ messageId: 'flag' }],
        },
        {
            name: 'a flag that mixes both spellings',
            code: "Shopware.Feature.silence('V6_8.0.0', () => { this.oldMethod(); });",
            errors: [{ messageId: 'flag' }],
        },
        {
            name: 'a callback passed by name',
            code: "Shopware.Feature.silence('V6_8_0_0', register);",
            errors: [{ messageId: 'callback' }],
        },
        {
            name: 'a call without arguments',
            code: 'Shopware.Feature.silence();',
            errors: [{ messageId: 'flag' }, { messageId: 'callback' }],
        },
        {
            name: 'an async callback, which is not fixed',
            code: "Shopware.Feature.silence('V6_8_0_0', async () => { await this.load(); });",
            errors: [{ messageId: 'async' }],
        },
        {
            name: 'an async expression body whose result is unused, which reports only the async',
            code: "Shopware.Feature.silence('V6_8_0_0', async () => this.load());",
            errors: [{ messageId: 'async' }],
        },
        {
            name: 'an async callback whose result is used',
            code: "const loading = Shopware.Feature.silence('V6_8_0_0', async function () { await this.load(); });",
            errors: [{ messageId: 'async' }],
        },
    ],
});

new RuleTester({
    languageOptions: { parser: require('@typescript-eslint/parser'), ecmaVersion: 2022, sourceType: 'module' },
}).run('silence-callback-shape (TypeScript)', rule, {
    valid: [
        {
            name: 'a typed expression body whose result is used',
            code: "const value = Shopware.Feature.silence('V6_8_0_0', (): number => getter.call(vm) as number);",
        },
    ],
    invalid: [
        {
            name: 'a typed expression body whose result is unused',
            code: "Shopware.Feature.silence('V6_8_0_0', (): void => this.initModuleLocales() as void);",
            output: "Shopware.Feature.silence('V6_8_0_0', (): void => { this.initModuleLocales() as void; });",
            errors: [{ messageId: 'expressionBody' }],
        },
        {
            name: 'an expression body with a non-void return type whose result is unused, which is not fixed',
            code: "Shopware.Feature.silence('V6_8_0_0', (): number => this.countModules());",
            output: null,
            errors: [{ messageId: 'expressionBody' }],
        },
    ],
});
