/**
 * @sw-package framework
 */

const fs = require('fs');
const os = require('os');
const path = require('path');
const { RuleTester } = require('eslint');
const rule = require('../sweep-major-deprecations');

const options = [{ version: 'v6.8.0' }];
const guard = "Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'sw-example.oldTitle is deprecated.');";

/**
 * A component directory with a template that reads `title` and mentions `oldTitle` only in a comment, so a member
 * in its `index.js` counts as used exactly when the template reads it.
 */
const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'sweep-major-deprecations-'));
const filename = path.join(directory, 'index.js');

fs.writeFileSync(
    path.join(directory, 'sw-example.html.twig'),
    '{# @deprecated tag:v6.8.0 - `oldTitle` goes. #}\n<h1>{{ title }}</h1>\n<sw-select :rule-filter="ruleFilterDeprecated" />\n',
);

/**
 * A component that imports the template, with the computed members `computed`.
 */
function component(computed) {
    return `import template from './sw-example.html.twig';

export default {
    template,

    computed: {
${computed}
    },
};
`;
}

new RuleTester({
    languageOptions: {
        ecmaVersion: 2022,
        sourceType: 'module',
    },
}).run('sweep-major-deprecations (members)', rule, {
    valid: [
        {
            name: 'a marked public member without a guard',
            options,
            filename,
            code: component(
                '        /** @deprecated tag:v6.8.0 - Use title. */\n        oldTitle() {\n            return 1;\n        },',
            ),
        },
        {
            name: 'a guarded member of another major',
            options,
            filename,
            code: component(
                `        /** @deprecated tag:v6.9.0 - Use title. */\n        oldTitle() {\n            Shopware.Feature.triggerDeprecationOrThrow('V6_9_0_0', 'x');\n        },`,
            ),
        },
        {
            name: 'a marked entry of the object that data() returns',
            options,
            filename,
            code: `export default {
    data() {
        return {
            /**
             * @private
             * @deprecated tag:v6.8.0 - x
             */
            oldTitle: null,
        };
    },
};`,
        },
        {
            name: 'a guarded member in a spec, which only mocks it',
            options,
            filename: path.join(directory, 'index.spec.js'),
            code: `const mock = {\n    /** @deprecated tag:v6.8.0 - x */\n    oldTitle() {\n        ${guard}\n    },\n};\nit('x', () => mock);`,
        },
    ],

    invalid: [
        {
            name: 'a guarded computed nothing uses any more',
            options,
            filename,
            code: component(`        title() {
            return 'title';
        },

        /**
         * @deprecated tag:v6.8.0 - Use title instead.
         */
        oldTitle() {
            ${guard}

            return this.title;
        },`),
            output: component(`        title() {
            return 'title';
        },`),
            errors: [{ messageId: 'member', data: { name: 'oldTitle', version: 'v6.8.0' } }],
        },
        {
            name: 'a computed with a guarded getter',
            options,
            filename,
            code: component(`        /** @deprecated tag:v6.8.0 - x */
        oldTitle: {
            get() {
                ${guard}
                return 1;
            },
            set() {},
        },
        title() {
            return 2;
        },`),
            output: component('        title() {\n            return 2;\n        },'),
            errors: [{ messageId: 'member' }],
        },
        {
            name: 'a prop with the deprecated option',
            options,
            filename,
            code: `export default {
    props: {
        /** @deprecated tag:v6.8.0 - x */
        productStates: {
            type: Array,
            deprecated: { version: 'v6.8.0.0', comment: 'x' },
        },
        title: { type: String },
    },
};`,
            output: `export default {
    props: {
        title: { type: String },
    },
};`,
            errors: [{ messageId: 'member', data: { name: 'productStates', version: 'v6.8.0' } }],
        },
        {
            name: 'a guarded member of an object outside a component, like a store getter',
            options,
            filename,
            code: `export const getters = {\n    /** @deprecated tag:v6.8.0 - x */\n    oldTitle() {\n        ${guard}\n    },\n\n    title() {\n        return 1;\n    },\n};`,
            output: 'export const getters = {\n    title() {\n        return 1;\n    },\n};',
            errors: [{ messageId: 'member', data: { name: 'oldTitle', version: 'v6.8.0' } }],
        },
        {
            name: 'a member guarded through this.Feature, like the accessors of the Shopware object',
            options,
            filename,
            code: `class Example {\n    /** @deprecated tag:v6.8.0 - x */\n    get oldTitle() {\n        this.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'x');\n\n        return 1;\n    }\n\n    title() {}\n}`,
            output: 'class Example {\n    title() {}\n}',
            errors: [{ messageId: 'member', data: { name: 'oldTitle', version: 'v6.8.0' } }],
        },
        {
            name: 'a private helper without a guard',
            options,
            filename,
            code: `class Loader {\n    /**\n     * @private\n     * @deprecated tag:v6.8.0 - x\n     */\n    loadOld() {}\n\n    load() {}\n}`,
            output: 'class Loader {\n    load() {}\n}',
            errors: [{ messageId: 'member', data: { name: 'loadOld', version: 'v6.8.0' } }],
        },
        {
            name: 'a guarded member the script still uses',
            options,
            filename,
            code: component(
                `        /** @deprecated tag:v6.8.0 - x */\n        oldTitle() {\n            ${guard}\n        },\n        title() {\n            return this.oldTitle;\n        },`,
            ),
            output: null,
            errors: [
                {
                    message:
                        'The sweep keeps `oldTitle`, marked for v6.8.0, because this file or its template still uses ' +
                        'it. Remove the uses first.',
                },
            ],
        },
        {
            name: 'a private member the template still binds',
            options,
            filename,
            code: component(
                '        /**\n         * @private\n         * @deprecated tag:v6.8.0 - x\n         */\n        ruleFilterDeprecated() {\n            return undefined;\n        },',
            ),
            output: null,
            errors: [{ messageId: 'memberInUse', data: { name: 'ruleFilterDeprecated', version: 'v6.8.0' } }],
        },
    ],
});
