/**
 * @sw-package framework
 */

const { RuleTester } = require('eslint');
const rule = require('../require-deprecation-guard');

const ruleTester = new RuleTester({
    languageOptions: {
        ecmaVersion: 2022,
        sourceType: 'module',
    },
});

const guard = "Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'x is deprecated. Use y instead.');";
const deprecated = '/** @deprecated tag:v6.8.0 - Use y instead. */';

const withAsyncGuardHop = [{ asyncGuardHop: true }];
const hop =
    "// Ends the caller's `Feature.silence()` before the body, so it silences only this guard.\nawait Promise.resolve();";

ruleTester.run('require-deprecation-guard', rule, {
    valid: [
        {
            name: 'an async member with the hop after its guard',
            options: withAsyncGuardHop,
            code: `export default { methods: { ${deprecated} async save() {
                ${guard}
                ${hop}
                await this.repository.save(this.entity);
            } } };`,
        },
        {
            name: 'an async member with nothing after its guard',
            options: withAsyncGuardHop,
            code: `export default { methods: { ${deprecated} async save() { ${guard} } } };`,
        },
        {
            name: "a sync member, which a caller's silence covers to its end",
            options: withAsyncGuardHop,
            code: `export default { methods: { ${deprecated} save() { ${guard} this.repository.save(this.entity); } } };`,
        },
        {
            name: 'an async member without a marker, which has no guard',
            options: withAsyncGuardHop,
            code: 'export default { methods: { async save() { await this.repository.save(this.entity); } } };',
        },
        {
            name: 'an async member without the hop while the check is off',
            code: `export default { methods: { ${deprecated} async save() { ${guard} await this.repository.save(this.entity); } } };`,
        },
    ],

    invalid: [
        {
            name: 'an async member without the hop after its guard',
            options: withAsyncGuardHop,
            code: `export default {
    methods: {
        ${deprecated}
        async save() {
            ${guard}
            await this.repository.save(this.entity);
        },
    },
};`,
            errors: [
                {
                    messageId: 'asyncGuardHop',
                    data: { name: 'save' },
                    line: 5,
                    suggestions: [
                        {
                            messageId: 'insertHop',
                            output: `export default {
    methods: {
        ${deprecated}
        async save() {
            ${guard}
            // Ends the caller's \`Feature.silence()\` before the body, so it silences only this guard.
            await Promise.resolve();
            await this.repository.save(this.entity);
        },
    },
};`,
                        },
                    ],
                },
            ],
        },
        {
            name: 'an async method of a deprecated class without the hop',
            options: withAsyncGuardHop,
            code: `${deprecated} export class Old { async run() { ${guard} await this.load(); } }`,
            errors: [
                {
                    messageId: 'asyncGuardHop',
                    data: { name: 'run' },
                    suggestions: [
                        {
                            messageId: 'insertHop',
                            output: `${deprecated} export class Old { async run() { ${guard}\n// Ends the caller's \`Feature.silence()\` before the body, so it silences only this guard.\nawait Promise.resolve(); await this.load(); } }`,
                        },
                    ],
                },
            ],
        },
        {
            name: 'an async accessor of a deprecated computed without the hop, named after the computed',
            options: withAsyncGuardHop,
            code: `export default { computed: { ${deprecated} total: { async set(value) { ${guard} await this.save(value); } } } };`,
            errors: [
                {
                    messageId: 'asyncGuardHop',
                    data: { name: 'total' },
                    suggestions: [
                        {
                            messageId: 'insertHop',
                            output: `export default { computed: { ${deprecated} total: { async set(value) { ${guard}\n// Ends the caller's \`Feature.silence()\` before the body, so it silences only this guard.\nawait Promise.resolve(); await this.save(value); } } } };`,
                        },
                    ],
                },
            ],
        },
        {
            name: 'a deprecated async member without a guard, which only misses the guard',
            options: withAsyncGuardHop,
            code: `export default { methods: { ${deprecated} async save() { await this.repository.save(this.entity); } } };`,
            errors: [{ messageId: 'missingGuard', data: { name: 'save', flag: 'V6_8_0_0' } }],
        },
    ],
});
