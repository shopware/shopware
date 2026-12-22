/**
 * @sw-package framework
 */

const fs = require('fs');
const os = require('os');
const path = require('path');
const { RuleTester } = require('eslint');
const tsParser = require('@typescript-eslint/parser');
const rule = require('./restrict-allow-deprecation');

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
        'methods',
        '  onOldSave(): any  [deprecated tag:v6.8.0]',
    ]),
    'public-api/app/sw-list.api.md': report([
        'component sw-list  public  js',
        '  source src/app/sw-list/index.js',
        '',
        'computed',
        '  oldFilter: any  [deprecated tag:v6.8.0]',
    ]),
    'public-api/app/sw-old-card.api.md': report([
        'component sw-old-card  public  js  [deprecated tag:v6.8.0]',
        '  source src/app/sw-old-card/index.js',
    ]),
    'public-api/app/sw-field.api.md': report([
        'component sw-field  public  js',
        '  source src/app/sw-field/index.js',
        '',
        'props',
        '  legacy?: boolean  default=false  [deprecated tag:v6.8.0]',
    ]),
    'public-api/core/order-service.api.md': report([
        'service orderService  public',
        '  source src/core/order.service.js',
        '',
        'methods',
        '  toggle(): any  [deprecated tag:v6.8.0]',
    ]),
    'src/app/sw-host/index.js': `
export default {
    methods: {
        onOldSave() {
            Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'sw-host.onOldSave() is deprecated.');
        },
    },
};
`,
    'src/app/sw-list/index.js': `
import { deprecatedComputed } from './deprecated-members';

export default { computed: { ...deprecatedComputed } };
`,
    'src/app/sw-list/deprecated-members.ts': `
export const deprecatedComputed = {
    oldFilter() {
        Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'sw-list.oldFilter is deprecated.');
        return null;
    },
};
`,
    'src/app/sw-old-card/index.js': "export default { template: '<div />', deprecated: '6.8' };",
    'src/app/sw-field/index.js': `
export default {
    props: {
        legacy: { type: Boolean, deprecated: { version: 'v6.8.0.0', comment: 'Use label instead.' } },
    },
};
`,
    'src/app/shim/options-shim.ts': `
export function warnOverride(componentName: string) {
    Shopware.Feature.triggerDeprecationOrThrow(
        'V6_9_0_0',
        \`Component "\${componentName}" is being overridden with Options API patterns.\`,
    );
}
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
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'restrict-allow-deprecation-'));

    Object.entries(FILES).forEach(([file, content]) => {
        fs.mkdirSync(path.dirname(path.join(root, file)), { recursive: true });
        fs.writeFileSync(path.join(root, file), content);
    });

    return root;
}

const root = writeAdministration();
const hostSpec = path.join(root, 'src/app/sw-host/sw-host.spec.js');
const oldCardSpec = path.join(root, 'src/app/sw-old-card/sw-old-card.spec.js');

/** How a disable of the rule under test starts, as RuleTester registers it. */
const DISABLE = '// eslint-disable-next-line rule-to-test/restrict-allow-deprecation --';

/**
 * A spec at `file` below the fixture that allows `argument` in its `beforeEach`.
 */
function allowing(argument, file = hostSpec) {
    return {
        filename: file,
        code: `describe('x', () => {\n    beforeEach(() => {\n        allowDeprecation(${argument});\n    });\n});`,
    };
}

describe('restrict-allow-deprecation', () => {
    afterAll(() => {
        fs.rmSync(root, { recursive: true, force: true });
    });

    new RuleTester({
        languageOptions: {
            ecmaVersion: 2022,
            sourceType: 'module',
        },
    }).run('restrict-allow-deprecation', rule, {
        valid: [
            {
                name: 'the component option of the spec’s own component',
                ...allowing('\'The component "sw-old-card" is deprecated\'', oldCardSpec),
            },
            {
                name: 'a member guard of the spec’s own component',
                ...allowing("'sw-host.onOldSave() is deprecated'"),
            },
            {
                name: 'a split spec in the folder named after the component',
                ...allowing(
                    "'sw-host.onOldSave() is deprecated'",
                    path.join(root, 'src/app/sw-host/sw-host.spec/legacy.spec.js'),
                ),
            },
            {
                name: 'a guard in a sibling file of the component',
                ...allowing("'sw-list.oldFilter is deprecated'", path.join(root, 'src/app/sw-list/sw-list.spec.js')),
            },
            {
                name: 'a deprecated prop of the spec’s own component, matched in part',
                ...allowing('\'The prop "legacy" of the component\'', path.join(root, 'src/app/sw-field/sw-field.spec.js')),
            },
            {
                name: 'the first line of a component message, as the runtime reports it',
                ...allowing(
                    '\'The component "sw-old-card" is deprecated and will be removed in Shopware 6.8.\'',
                    oldCardSpec,
                ),
            },
            {
                name: 'a RegExp of the first line of a prop message, up to its version',
                ...allowing(
                    String.raw`/^The prop "legacy" of the component "sw-field" is deprecated and will be removed in Shopware /`,
                    path.join(root, 'src/app/sw-field/sw-field.spec.js'),
                ),
            },
            {
                name: 'a RegExp that names the version of a `deprecated` option',
                ...allowing(
                    String.raw`/^The component "sw-old-card" is deprecated and will be removed in Shopware 6\.8\.$/`,
                    oldCardSpec,
                ),
            },
            {
                name: 'a RegExp literal',
                ...allowing(
                    String.raw`/^orderService\.\w+\(\) is deprecated/`,
                    path.join(root, 'src/core/order.service.spec.js'),
                ),
            },
            {
                name: 'a template literal without placeholders',
                ...allowing('`sw-host.onOldSave() is deprecated`'),
            },
            {
                name: 'a const of the file',
                filename: hostSpec,
                code: "const oldSave = 'sw-host.onOldSave() is deprecated';\nbeforeEach(() => { allowDeprecation(oldSave); });",
            },
            {
                name: 'an exception with a reason of 20 characters or more',
                filename: path.join(root, 'src/app/sw-card-list.spec.js'),
                code: `${DISABLE} mounts every card, including the deprecated ones\nallowDeprecation('The component "sw-old-card" is deprecated');`,
            },
            {
                name: 'a short reason on an eslint-disable-line, which also hides the report on its own line',
                filename: hostSpec,
                code: 'allowDeprecation(\'The component "sw-old-card" is deprecated\'); // eslint-disable-line rule-to-test/restrict-allow-deprecation -- legacy',
            },
            {
                name: 'a const with a type in a TypeScript spec',
                filename: oldCardSpec.replace(/\.js$/, '.ts'),
                code: 'const message: string = \'The component "sw-old-card" is deprecated\';\nallowDeprecation(message);',
                languageOptions: { parser: tsParser },
            },
            {
                name: 'a spec outside of every Administration with a snapshot',
                ...allowing("'anything'", path.join(os.tmpdir(), 'outside', 'any.spec.js')),
            },
        ],

        invalid: [
            {
                name: 'a deprecation of another component',
                ...allowing('\'The component "sw-old-card" is deprecated\''),
                errors: [
                    {
                        messageId: 'foreign',
                        data: {
                            expected: '\'The component "sw-old-card" is deprecated\'',
                            message: 'The component "sw-old-card" is deprecated and will be removed in Shopware 6.8.',
                            directory: 'src/app/sw-old-card',
                        },
                        line: 3,
                    },
                ],
            },
            {
                name: 'a spec in a parent directory of the deprecated component',
                ...allowing(
                    '\'The component "sw-old-card" is deprecated\'',
                    path.join(root, 'src/app/sw-card-list.spec.js'),
                ),
                errors: [{ messageId: 'foreign' }],
            },
            {
                name: 'text that also matches a deprecation of other code',
                ...allowing("'is deprecated'"),
                errors: [{ messageId: 'foreign' }],
            },
            {
                name: 'a guard of a service in a component spec',
                ...allowing("'orderService.toggle() is deprecated'"),
                errors: [
                    {
                        messageId: 'foreign',
                        data: {
                            expected: "'orderService.toggle() is deprecated'",
                            message: 'orderService.toggle() is deprecated.',
                            directory: 'src/core',
                        },
                    },
                ],
            },
            {
                name: 'text that no message contains',
                ...allowing("'sw-host.onNewSave() is deprecated'"),
                errors: [{ messageId: 'unknown', data: { expected: "'sw-host.onNewSave() is deprecated'" } }],
            },
            {
                name: 'text that goes on after the subject of a component message in other words than the runtime',
                ...allowing('\'The component "sw-old-card" is deprecated. Use\'', oldCardSpec),
                errors: [{ messageId: 'unknown' }],
            },
            {
                name: 'text that only a placeholder could hold',
                ...allowing("'sw-x'", path.join(root, 'src/app/shim/options-shim.spec.ts')),
                errors: [{ messageId: 'unknown' }],
            },
            {
                name: 'text that spans a placeholder of the message',
                ...allowing(
                    '\'Component "sw-x" is being overridden\'',
                    path.join(root, 'src/app/shim/options-shim.integrative.spec.ts'),
                ),
                errors: [{ messageId: 'unknown' }],
            },
            {
                name: 'a variable that is not const',
                filename: hostSpec,
                code: "let oldSave = 'sw-host.onOldSave() is deprecated';\nallowDeprecation(oldSave);",
                errors: [{ messageId: 'nonLiteral', line: 2 }],
            },
            {
                name: 'an imported message',
                filename: hostSpec,
                code: "import { oldSave } from './messages';\nallowDeprecation(oldSave);",
                errors: [{ messageId: 'nonLiteral' }],
            },
            {
                name: 'a template literal with a placeholder',
                ...allowing('`sw-host.${name}() is deprecated`'),
                errors: [{ messageId: 'nonLiteral' }],
            },
            {
                name: 'no argument',
                ...allowing(''),
                errors: [{ messageId: 'nonLiteral' }],
            },
            {
                name: 'an exception with a short reason',
                filename: hostSpec,
                code: `${DISABLE} legacy\nallowDeprecation('The component "sw-old-card" is deprecated');`,
                errors: [{ messageId: 'shortReason', line: 1 }],
            },
            {
                name: 'an exception without a reason, among other rules',
                filename: hostSpec,
                code: '// eslint-disable-next-line no-undef, rule-to-test/restrict-allow-deprecation\nallowDeprecation(\'The component "sw-old-card" is deprecated\');',
                errors: [{ messageId: 'shortReason', line: 1 }],
            },
        ],
    });
});
