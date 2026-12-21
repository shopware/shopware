/**
 * @sw-package framework
 */

const fs = require('fs');
const os = require('os');
const path = require('path');
const { RuleTester } = require('eslint');
const tsParser = require('@typescript-eslint/parser');
const rule = require('./deprecated-test-shape');

/**
 * A text block of a snapshot report, as `composer admin:generate-public-api` writes one per unit.
 */
function report(lines) {
    return `# Unit\n\n\`\`\`text\n${lines.join('\n')}\n\`\`\`\n`;
}

/** The snapshot and the sources of a small Administration, by path below its root. */
const FILES = {
    'public-api/index.json': '{}',
    'public-api/app/sw-host.api.md': report([
        'component sw-host  public  js',
        '  source src/app/sw-host/index.js',
        '',
        'computed',
        '  oldTitle: any  [deprecated tag:v6.8.0]',
        '',
        'methods',
        '  onOldSave(): any  [deprecated tag:v6.8.0]',
        '  oldHelper(): any  [deprecated tag:v6.8.0] [private]',
        '  onSave(): any',
    ]),
    'public-api/app/sw-old-card.api.md': report([
        'component sw-old-card  public  js  [deprecated tag:v6.8.0]',
        '  source src/app/sw-old-card/index.js',
    ]),
    'public-api/core/order-service.api.md': report([
        'service orderService  public',
        '  source src/core/order.service.js',
        '',
        'methods',
        '  toggle(): any  [deprecated tag:v6.8.0]',
    ]),
    'public-api/core/shopware-store.api.md': report([
        'global Shopware.Store  public  js  instance',
        '  source src/app/store/index.js',
        '',
        'methods',
        '  get(): any  [deprecated tag:v6.8.0]',
    ]),
    'src/app/sw-host/index.js': `
export default {
    computed: {
        oldTitle() {
            Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'sw-host.oldTitle is deprecated.');
            return '';
        },
    },
    methods: {
        onOldSave() {
            Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'sw-host.onOldSave() is deprecated.');
        },
        oldHelper() {
            Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'sw-host.oldHelper() is deprecated.');
        },
        onSave() {},
    },
};
`,
    'src/app/sw-old-card/index.js': "export default { template: '<div />', deprecated: '6.8' };",
    'src/app/store/index.js': `
export default {
    get() {
        Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'Shopware.Store.get() is deprecated.');
    },
};
`,
    'src/core/order.service.js': `
export default class OrderService {
    toggle() {
        Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'orderService.toggle() is deprecated.');
    }
}
`,
};

/**
 * Writes the small Administration below a new temporary folder and returns that folder, so a test that names a spec
 * below it as its `filename` reads this snapshot instead of the real one.
 */
function writeAdministration() {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'deprecated-test-shape-'));

    Object.entries(FILES).forEach(([file, content]) => {
        fs.mkdirSync(path.dirname(path.join(root, file)), { recursive: true });
        fs.writeFileSync(path.join(root, file), content);
    });

    return root;
}

const root = writeAdministration();
const hostSpec = path.join(root, 'src/app/sw-host/sw-host.spec.js');
const oldCardSpec = path.join(root, 'src/app/sw-old-card/sw-old-card.spec.js');
const orderServiceSpec = path.join(root, 'src/core/order.service.spec.js');

/** The marker the major finds an `it.deprecated('v6.8.0.0')` test by. */
const MARKER = '// @deprecated tag:v6.8.0 - The test will be removed with the deprecated method.';

/**
 * A spec of `sw-host` with `test` as its only test, below the marker when one is given.
 */
function hostTest(test, marker = '') {
    return { filename: hostSpec, code: `describe('sw-host', () => {\n${marker}\n${test}\n});` };
}

describe('deprecated-test-shape', () => {
    afterAll(() => {
        fs.rmSync(root, { recursive: true, force: true });
    });

    new RuleTester({
        languageOptions: {
            ecmaVersion: 2022,
            sourceType: 'module',
        },
    }).run('deprecated-test-shape', rule, {
        valid: [
            {
                name: 'an it.deprecated() test with its marker that asserts the deprecation it reads',
                ...hostTest(
                    `it.deprecated('v6.8.0.0')('saves the old way', () => {
    wrapper.vm.onOldSave();
    expect(deprecations).toHaveTriggered('sw-host.onOldSave()');
});`,
                    MARKER,
                ),
            },
            {
                name: 'a marker above the doc comment of the test',
                ...hostTest("it.deprecated('v6.8.0.0')('works', () => {});", `${MARKER}\n/** @behavior */`),
            },
            {
                name: 'a marker above the describe() around the test',
                filename: hostSpec,
                code: `${MARKER}\ndescribe('legacy', () => {\n    it.deprecated('v6.8.0.0')('works', () => {});\n});`,
            },
            {
                name: 'a marker in the file header',
                filename: hostSpec,
                code: `/**\n * @sw-package framework\n *\n * @deprecated tag:v6.8.0 - The spec will be removed with the legacy mode.\n */\n\nimport { deprecations } from 'test/_helper_/deprecations';\n\ndescribe('legacy', () => {\n    it.deprecated('v6.8.0.0')('works', () => {});\n});`,
            },
            {
                name: 'an it.deprecated() test whose beforeAll() reads a deprecated computed, before the deprecation log',
                ...hostTest(
                    `beforeAll(() => {\n    wrapper.vm.oldTitle;\n});\n${MARKER}\nit.deprecated('v6.8.0.0')('reads', () => {});`,
                ),
            },
            {
                name: 'an it.deprecated() test with a table',
                ...hostTest("it.deprecated('v6.8.0.0').each([1])('works for %s', () => {});", MARKER),
            },
            {
                name: 'an it.deprecated() test of a named flag, without a marker',
                ...hostTest("it.deprecated('DOCUMENT_GENERATION_REWORK')('works', () => {});"),
            },
            {
                name: 'a plain test that uses what stays',
                ...hostTest("it('saves', () => {\n    wrapper.vm.onSave();\n});"),
            },
            {
                name: 'a plain test that reads a member of the same name on something else than the component',
                ...hostTest("it('reads the store', () => {\n    Shopware.Store.get('swHost').oldTitle;\n});"),
            },
            {
                name: 'a deprecated member outside of a test',
                ...hostTest("const save = () => wrapper.vm.onOldSave();\nit('saves', () => {});"),
            },
            {
                name: 'an it.deprecated() test that reads a private member without asserting it',
                ...hostTest("it.deprecated('v6.8.0.0')('helps', () => {\n    wrapper.vm.oldHelper();\n});", MARKER),
            },
            {
                name: 'an it.deprecated() test without an assertion in a spec that allows deprecations',
                filename: hostSpec,
                code: `beforeEach(() => { allowDeprecation('sw-host.oldTitle'); });\n${MARKER}\nit.deprecated('v6.8.0.0')('reads', () => {\n    wrapper.vm.oldTitle;\n});`,
            },
            {
                name: 'a service of the same directory that the spec is not named after',
                filename: path.join(root, 'src/core/cart.service.spec.js'),
                code: "it('toggles', () => {\n    service.toggle();\n});",
            },
            {
                name: 'an it.deprecated() test of an earlier major',
                ...hostTest(
                    "it.deprecated('v6.7.0.0')('saves', () => {\n    wrapper.vm.onOldSave();\n    expect(deprecations).toHaveTriggered('sw-host.onOldSave()');\n});",
                    '// @deprecated tag:v6.7.0 - The test will be removed with the deprecated method.',
                ),
            },
            {
                name: 'a deprecated component mounted in its it.deprecated() test',
                filename: oldCardSpec,
                code: `${MARKER}\nit.deprecated('v6.8.0.0')('renders', async () => {\n    await mount(await wrapTestComponent('sw-old-card'));\n});`,
            },
            {
                name: 'a deprecated component mounted in a hook that only it.deprecated() tests run',
                filename: oldCardSpec,
                code: `describe('sw-old-card', () => {\n    beforeEach(async () => {\n        await mount(await wrapTestComponent('sw-old-card'));\n    });\n\n    ${MARKER}\n    it.deprecated('v6.8.0.0')('renders', () => {});\n});\n\nit('renders nothing', () => {});`,
            },
            {
                name: 'a global of an index file in the directory of a spec that is not named after it',
                filename: path.join(root, 'src/app/store/tabs.store.spec.js'),
                code: "it('gets the store', () => {\n    Shopware.Store.get('tabs');\n});",
            },
            {
                name: 'a local fake that only decides a named flag',
                ...hostTest(
                    "it('renders', () => {\n    mount(component, { global: { provide: { feature: { isActive: (flag) => flag === 'DOCUMENT_GENERATION_REWORK' } } } });\n});",
                ),
            },
            {
                name: 'an empty list of active flags',
                ...hostTest('beforeEach(() => {\n    global.activeFeatureFlags = [];\n});'),
            },
            {
                name: 'a spy on the flag check that keeps its result',
                ...hostTest("it('checks', () => {\n    const spy = jest.spyOn(Shopware.Feature, 'isActive');\n});"),
            },
            {
                name: 'a spy on the flag check that only decides a named flag',
                ...hostTest(
                    "it('checks', () => {\n    jest.spyOn(Shopware.Feature, 'isActive').mockImplementation((flag) => flag === 'DOCUMENT_GENERATION_REWORK');\n});",
                ),
            },
            {
                name: 'a spy on the flag check that answers false for every flag but a named one',
                ...hostTest(
                    "beforeEach(() => {\n    jest.spyOn(Shopware.Feature, 'isActive').mockImplementation((flag) => {\n        if (flag !== 'DOCUMENT_GENERATION_REWORK') {\n            return false;\n        }\n\n        return true;\n    });\n});",
                ),
            },
            {
                name: 'a check of a named flag in a test',
                ...hostTest(
                    "it('checks', () => {\n    if (Shopware.Feature.isActive('DOCUMENT_GENERATION_REWORK')) {}\n});",
                ),
            },
            {
                name: 'a typed TypeScript spec',
                filename: hostSpec.replace(/\.js$/, '.ts'),
                code: `${MARKER}\nit.deprecated('v6.8.0.0')('saves', () => {\n    (wrapper.vm as Host).onOldSave();\n    expect(deprecations).toHaveTriggered('sw-host.onOldSave()');\n});`,
                languageOptions: { parser: tsParser },
            },
            {
                name: 'a spec outside of every Administration with a snapshot',
                filename: path.join(os.tmpdir(), 'outside', 'any.spec.js'),
                code: "it('saves', () => {\n    wrapper.vm.onOldSave();\n});",
            },
        ],

        invalid: [
            {
                name: 'an it.deprecated() test without a marker',
                ...hostTest("it.deprecated('v6.8.0.0')('works', () => {});"),
                errors: [
                    { messageId: 'markerMissing', data: { flag: 'v6.8.0.0', version: 'v6.8.0' }, line: 3, column: 1 },
                ],
            },
            {
                name: 'an it.deprecated() test of another major than the file header marks',
                filename: hostSpec,
                code: `/**\n * @sw-package framework\n *\n * @deprecated tag:v6.8.0 - The spec will be removed with the legacy mode.\n */\n\nimport { deprecations } from 'test/_helper_/deprecations';\n\nit.deprecated('v6.9.0.0')('works', () => {});`,
                errors: [{ messageId: 'markerMissing', data: { flag: 'v6.9.0.0', version: 'v6.9.0' } }],
            },
            {
                name: 'a marker of another major',
                ...hostTest(
                    "it.deprecated('v6.8.0.0')('works', () => {});",
                    '// @deprecated tag:v6.9.0 - The test will be removed with the deprecated method.',
                ),
                errors: [
                    { messageId: 'markerVersion', data: { flag: 'v6.8.0.0', version: 'v6.8.0', found: 'v6.9.0' } },
                ],
            },
            {
                name: 'a plain test that calls a deprecated method',
                ...hostTest("it('saves', () => {\n    wrapper.vm.onOldSave();\n    wrapper.vm.onOldSave();\n});"),
                errors: [
                    {
                        messageId: 'plainTouches',
                        data: { what: '`sw-host.onOldSave()`', version: 'v6.8.0', flag: 'v6.8.0.0' },
                        line: 4,
                    },
                ],
            },
            {
                name: 'a plain test that spies on a deprecated method',
                ...hostTest("it('saves', () => {\n    jest.spyOn(wrapper.vm, 'onOldSave');\n});"),
                errors: [
                    {
                        messageId: 'plainTouches',
                        data: { what: '`sw-host.onOldSave()`', version: 'v6.8.0', flag: 'v6.8.0.0' },
                    },
                ],
            },
            {
                name: 'a plain test with a table that reads a deprecated computed',
                ...hostTest("it.each([1])('reads %s', () => {\n    expect(wrapper.vm.oldTitle).toBe('');\n});"),
                errors: [
                    { messageId: 'plainTouches', data: { what: '`sw-host.oldTitle`', version: 'v6.8.0', flag: 'v6.8.0.0' } },
                ],
            },
            {
                name: 'a plain test in a split spec of the component',
                filename: path.join(root, 'src/app/sw-host/sw-host.spec/legacy.spec.js'),
                code: "it('saves', () => {\n    wrapper.vm.onOldSave();\n});",
                errors: [{ messageId: 'plainTouches' }],
            },
            {
                name: 'a plain test that calls a deprecated method of the service',
                filename: orderServiceSpec,
                code: "it('toggles', () => {\n    orderService.toggle();\n});",
                errors: [
                    {
                        messageId: 'plainTouches',
                        data: { what: '`orderService.toggle()`', version: 'v6.8.0', flag: 'v6.8.0.0' },
                    },
                ],
            },
            {
                name: 'an it.deprecated() test of a later major',
                ...hostTest(
                    "it.deprecated('v6.9.0.0')('saves', () => {\n    wrapper.vm.onOldSave();\n    expect(deprecations).toHaveTriggered('sw-host.onOldSave()');\n});",
                    '// @deprecated tag:v6.9.0 - The test will be removed with the deprecated method.',
                ),
                errors: [
                    {
                        messageId: 'plainTouches',
                        data: { what: '`sw-host.onOldSave()`', version: 'v6.8.0', flag: 'v6.8.0.0' },
                    },
                ],
            },
            {
                name: 'a plain test that calls a deprecated method on a typed component',
                filename: hostSpec.replace(/\.js$/, '.ts'),
                code: "it('saves', () => {\n    (wrapper.vm as unknown as Host).onOldSave();\n});",
                languageOptions: { parser: tsParser },
                errors: [{ messageId: 'plainTouches' }],
            },
            {
                name: 'a test with the major flag active that reads a deprecated computed',
                ...hostTest("it.activeFeatureFlags(['v6.8.0.0'])('reads', () => {\n    wrapper.vm.oldTitle;\n});"),
                errors: [
                    {
                        messageId: 'majorTouches',
                        data: { activeFlag: 'v6.8.0.0', what: '`sw-host.oldTitle`', version: 'v6.8.0', flag: 'v6.8.0.0' },
                    },
                ],
            },
            {
                name: 'a test with a later major flag active that reads a deprecated computed',
                ...hostTest("it.activeFeatureFlags(['v6.9.0.0'])('reads', () => {\n    wrapper.vm.oldTitle;\n});"),
                errors: [
                    {
                        messageId: 'majorTouches',
                        data: { activeFlag: 'v6.9.0.0', what: '`sw-host.oldTitle`', version: 'v6.8.0', flag: 'v6.8.0.0' },
                    },
                ],
            },
            {
                name: 'a deprecated computed read in a hook of plain tests, reported once',
                ...hostTest("beforeEach(() => {\n    wrapper.vm.oldTitle;\n});\nit('a', () => {});\nit('b', () => {});"),
                errors: [
                    {
                        messageId: 'plainTouches',
                        data: { what: '`sw-host.oldTitle`', version: 'v6.8.0', flag: 'v6.8.0.0' },
                        line: 4,
                    },
                ],
            },
            {
                name: 'an it.deprecated() test that reads a deprecation without asserting it',
                ...hostTest("it.deprecated('v6.8.0.0')('reads', () => {\n    wrapper.vm.oldTitle;\n});", MARKER),
                errors: [{ messageId: 'unasserted', data: { what: '`sw-host.oldTitle`' }, line: 4 }],
            },
            {
                name: 'an it.deprecated() test whose beforeEach() reads a deprecation without asserting it',
                ...hostTest(
                    `beforeEach(() => {\n    wrapper.vm.oldTitle;\n});\n${MARKER}\nit.deprecated('v6.8.0.0')('reads', () => {});`,
                ),
                errors: [{ messageId: 'unasserted', data: { what: '`sw-host.oldTitle`' }, line: 4 }],
            },
            {
                name: 'an it.deprecated() test that only asserts the deprecation did not trigger',
                ...hostTest(
                    "it.deprecated('v6.8.0.0')('reads', () => {\n    wrapper.vm.oldTitle;\n    expect(deprecations).not.toHaveTriggered('sw-host.oldTitle');\n});",
                    MARKER,
                ),
                errors: [{ messageId: 'unasserted', data: { what: '`sw-host.oldTitle`' }, line: 4 }],
            },
            {
                name: 'a plain test that mounts the deprecated component of the spec',
                filename: oldCardSpec,
                code: "it('renders', async () => {\n    await mount(await wrapTestComponent('sw-old-card', { sync: true }));\n});",
                errors: [
                    {
                        messageId: 'deprecatedSubjectPlain',
                        data: { component: 'sw-old-card', version: 'v6.8.0', flag: 'v6.8.0.0' },
                        line: 1,
                    },
                ],
            },
            {
                name: 'a plain test that mounts the deprecated component through a helper of the file',
                filename: oldCardSpec,
                code: "it('renders', async () => {\n    await createWrapper();\n});\nasync function createWrapper() {\n    return mount(await wrapTestComponent('sw-old-card'));\n}",
                errors: [{ messageId: 'deprecatedSubjectPlain' }],
            },
            {
                name: 'plain tests whose describe mounts the deprecated component in a hook, through a helper of the file',
                filename: oldCardSpec,
                code: "describe('sw-old-card', () => {\n    beforeEach(async () => {\n        await createWrapper();\n    });\n\n    it('renders', () => {});\n    it('closes', () => {});\n});\nasync function createWrapper() {\n    return mount(await wrapTestComponent('sw-old-card'));\n}",
                errors: [
                    { messageId: 'deprecatedSubjectPlain', line: 6 },
                    { messageId: 'deprecatedSubjectPlain', line: 7 },
                ],
            },
            {
                name: 'a provided feature fake that answers every flag',
                ...hostTest(
                    "it('renders', () => {\n    mount(component, { global: { provide: { feature: { isActive: () => true } } } });\n});",
                ),
                errors: [{ messageId: 'localFeatureMock' }],
            },
            {
                name: 'a mocked $feature that names a major flag',
                ...hostTest(
                    "it('renders', () => {\n    mount(component, { global: { mocks: { $feature: { isActive: jest.fn((flag) => flag === 'v6.8.0.0') } } } });\n});",
                ),
                errors: [{ messageId: 'localFeatureMock' }],
            },
            {
                name: 'a list of active flags set by hand',
                ...hostTest("beforeEach(() => {\n    global.activeFeatureFlags = ['v6.8.0.0'];\n});"),
                errors: [{ messageId: 'manualFlag', data: { what: '`global.activeFeatureFlags`' } }],
            },
            {
                name: 'a list of active flags set by hand on window',
                ...hostTest("beforeEach(() => {\n    window.activeFeatureFlags = ['v6.8.0.0'];\n});"),
                errors: [{ messageId: 'manualFlag', data: { what: '`window.activeFeatureFlags`' } }],
            },
            {
                name: 'a replaced flag check',
                ...hostTest('beforeEach(() => {\n    Shopware.Feature.isActive = () => true;\n});'),
                errors: [{ messageId: 'manualFlag', data: { what: '`Shopware.Feature.isActive`' } }],
            },
            {
                name: 'a spy on the flag check with a mocked result',
                ...hostTest("beforeEach(() => {\n    jest.spyOn(Shopware.Feature, 'isActive').mockReturnValue(true);\n});"),
                errors: [{ messageId: 'manualFlag', data: { what: '`spyOn(Feature, "isActive")`' } }],
            },
            {
                name: 'a spy on the flag check that answers every flag but a named one',
                ...hostTest(
                    "beforeEach(() => {\n    jest.spyOn(Shopware.Feature, 'isActive').mockImplementation((flag) => flag !== 'DOCUMENT_GENERATION_REWORK');\n});",
                ),
                errors: [{ messageId: 'manualFlag', data: { what: '`spyOn(Feature, "isActive")`' } }],
            },
            {
                name: 'flags set with Feature.init()',
                ...hostTest("beforeEach(() => {\n    Shopware.Feature.init({ 'v6.8.0.0': true });\n});"),
                errors: [{ messageId: 'manualFlag', data: { what: '`Shopware.Feature.init()`' } }],
            },
            {
                name: 'a check of a major flag in a test',
                ...hostTest("it('saves', () => {\n    if (Shopware.Feature.isActive('V6_8_0_0')) {}\n});"),
                errors: [{ messageId: 'flagCheck', data: { flag: 'v6.8.0.0' } }],
            },
        ],
    });
});
