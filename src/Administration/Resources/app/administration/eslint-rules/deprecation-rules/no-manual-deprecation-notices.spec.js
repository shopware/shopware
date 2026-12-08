/**
 * @sw-package framework
 */

const { RuleTester } = require('eslint');
const rule = require('./no-manual-deprecation-notices');

const ruleTester = new RuleTester({
    languageOptions: {
        ecmaVersion: 2022,
        sourceType: 'module',
    },
});

const manualNotices = [
    {
        name: 'a notice written only in uppercase',
        code: "console.warn('[DEPRECATED] v6.8.0 - Theme config labels will be removed entirely');",
    },
    {
        name: 'console.warn carrying a deprecation notice',
        code: "console.warn('The $tc function is deprecated. Use $t instead.');",
    },
    {
        name: 'console.error carrying a deprecation notice',
        code: "console.error('sw-tabs is deprecated and will be removed.');",
    },
    {
        name: 'the debug utils through the global',
        code: `Shopware.Utils.debug.warn('sw-loader', 'The old usage of "sw-loader" is deprecated.');`,
    },
    {
        name: 'a destructured warn',
        code: `
const { warn } = Shopware.Utils.debug;
warn('sw-popover', 'The "resizeWidth" prop is deprecated.');
            `,
    },
    {
        name: 'a deprecation label before an opaque message',
        code: "function notify(message) { const { warn } = Shopware.Utils.debug; warn('Deprecation', message); }",
    },
    {
        name: 'the notice assembled by concatenation',
        code: `
console.warn(
    'sw-entity-listing: The "items" prop is deprecated ' +
        'and will be removed in v6.8.0.',
);
            `,
    },
    {
        name: 'the notice in a template literal',
        code: 'console.warn(`Block "${blockName}" uses a deprecated Twig override.`);',
    },
    {
        name: 'the notice spread from an array built above the call',
        code: `
const debugArgs = [
    'CORE',
    \`The extension "\${name}" uses a deprecated position identifier.\`,
];
Shopware.Utils.debug.error(...debugArgs);
            `,
    },
    {
        name: 'the notice chosen by a conditional',
        code: "console.warn(isOld ? 'this API is deprecated' : 'all good');",
    },
    {
        name: 'the notice as the default of a logical expression',
        code: "console.warn(customMessage || 'foo is deprecated');",
    },
    {
        name: 'the notice interpolated into a template literal from a variable',
        code: `
const NOTICE = 'x is deprecated';
console.warn(\`\${NOTICE} Use y.\`);
            `,
    },
    {
        name: 'a message variable declared in an enclosing block',
        code: `
function register(name) {
    const debugArgs = ['CORE', \`The extension "\${name}" uses a deprecated data set.\`];
    if (name) {
        Shopware.Utils.debug.error(...debugArgs);
    }
}
            `,
    },
    {
        name: 'a message whose initializer refers to itself',
        code: "var msg = msg + ' is deprecated'; console.warn(msg);",
    },
];

ruleTester.run('no-manual-deprecation-notices', rule, {
    valid: [
        {
            name: 'a log that is not about a deprecation',
            code: "console.warn('sw-number-field', 'Provided prop digits must be of type integer');",
        },
        {
            name: 'the guard itself',
            code: "Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'x is deprecated. Use y instead.');",
        },
        {
            name: 'a log method that is neither warn nor error',
            code: "console.log('sw-tabs is deprecated');",
        },
        {
            name: 'a bare call that is not warn or error',
            code: "notify('sw-tabs is deprecated');",
        },
        {
            name: 'a computed member access, even when the property identifier is named warn',
            code: "logger[warn]('sw-tabs is deprecated');",
        },
        {
            name: 'a parameter that shadows an outer deprecation message',
            code: `
                const msg = 'x is deprecated';
                function f(msg) { console.warn(msg); }
            `,
        },
        {
            name: 'a template literal interpolating a message that is not about a deprecation',
            code: `
                const name = 'foo';
                console.warn(\`\${name} failed\`);
            `,
        },
    ],

    invalid: manualNotices.map((testCase) => ({ ...testCase, errors: [{ messageId: 'manualNotice' }] })),
});
