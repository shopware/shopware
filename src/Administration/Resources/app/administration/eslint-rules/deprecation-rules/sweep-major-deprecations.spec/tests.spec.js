/**
 * @sw-package framework
 */

const { RuleTester } = require('eslint');
const rule = require('../sweep-major-deprecations');

const options = [{ version: 'v6.8.0' }];
const filename = 'src/app/sw-example/sw-example.spec.js';
const marker = '/**\n     * @deprecated tag:v6.8.0 - The old loading goes.\n     */';
const plainTest = "it('loads', () => {\n        expect(load()).toBe(1);\n    });";
const deprecatedTest = "it.deprecated('v6.8.0.0')('loads the old way', () => {\n        expect(loadOld()).toBe(1);\n    });";

new RuleTester({
    languageOptions: {
        ecmaVersion: 2022,
        sourceType: 'module',
    },
}).run('sweep-major-deprecations (specs)', rule, {
    valid: [
        {
            name: 'a deprecated test of another major',
            options,
            filename,
            code: "describe('sw-example', () => {\n    it.deprecated('v6.9.0.0')('loads', () => {});\n});",
        },
        {
            name: 'a describe whose tests a helper registers',
            options,
            filename,
            code: "describe('sw-example', () => {\n    runSharedTests();\n});\nit('loads', () => {});",
        },
        {
            name: 'a source file without tests',
            options,
            filename: 'src/app/sw-example/index.js',
            code: 'export default {};',
        },
        {
            name: 'a helper in the folder of a split spec, which Jest does not run',
            options,
            filename: 'src/app/sw-example/sw-example.spec/setup.js',
            code: "jest.mock('./api');",
        },
    ],

    invalid: [
        {
            name: 'a deprecated test of the major goes with its doc comment',
            options,
            filename,
            code: `describe('sw-example', () => {
    ${plainTest}

    ${marker}
    ${deprecatedTest}
});`,
            output: `describe('sw-example', () => {
    ${plainTest}
});`,
            errors: [{ messageId: 'deprecatedTest', data: { version: 'v6.8.0' } }],
        },
        {
            name: 'a deprecated test with a table',
            options,
            filename,
            code: `describe('sw-example', () => {
    ${plainTest}

    it.deprecated('V6_8_0_0').each([1, 2])('loads %s the old way', () => {});
});`,
            output: `describe('sw-example', () => {
    ${plainTest}
});`,
            errors: [{ messageId: 'deprecatedTest' }],
        },
        {
            name: 'a describe without a test goes with its hooks',
            options,
            filename,
            code: `describe('sw-example', () => {
    ${plainTest}

    describe('the old loading', () => {
        let wrapper;

        beforeEach(() => {
            wrapper = mount();
        });

        afterEach(() => {
            wrapper.unmount();
        });
    });
});`,
            output: `describe('sw-example', () => {
    ${plainTest}
});`,
            errors: [{ messageId: 'emptyDescribe' }],
        },
        {
            name: 'nested describes without a test go as a whole',
            options,
            filename,
            code: `describe('sw-example', () => {
    afterEach(() => {});

    describe('old', () => {});
});
it('loads', () => {});`,
            output: "it('loads', () => {});",
            errors: [{ messageId: 'emptyDescribe' }],
        },
        {
            name: 'the marker of the major in the file header goes with the deprecated tests it marks',
            options,
            filename,
            code: `/**
 * @sw-package framework
 *
 * @deprecated tag:v6.8.0 - The old loading goes.
 */

describe('sw-example', () => {
    ${plainTest}

    ${deprecatedTest}
});`,
            output: `/**
 * @sw-package framework
 */

describe('sw-example', () => {
    ${plainTest}
});`,
            errors: [{ messageId: 'headerMarker', data: { version: 'v6.8.0' } }, { messageId: 'deprecatedTest' }],
        },
        {
            name: 'a spec without a test that still makes calls is reported without a fix',
            options,
            filename,
            code: "import { runSharedTests } from './shared';\n\nrunSharedTests();",
            output: null,
            errors: [
                {
                    message:
                        'This spec has no test of its own, only calls that may register some. ' +
                        'Delete it by hand if they register none.',
                },
            ],
        },
        {
            name: 'a spec without a test is reported for the runner to delete',
            options,
            filename: 'src/app/sw-example/sw-example.spec/loading.spec.ts',
            code: "import { mount } from '@vue/test-utils';\n\njest.mock('./api');\n\nconst props = {};",
            output: null,
            errors: [
                {
                    message:
                        'This spec has no test. `npm run codemod:sweep-major` deletes it when it removed the last one, ' +
                        'delete it by hand otherwise.',
                },
            ],
        },
    ],
});
