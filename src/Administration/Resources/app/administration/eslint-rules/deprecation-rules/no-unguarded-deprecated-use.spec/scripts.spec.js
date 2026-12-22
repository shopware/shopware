/**
 * @sw-package framework
 */

const fs = require('fs');
const os = require('os');
const path = require('path');
const { RuleTester } = require('eslint');
const rule = require('../no-unguarded-deprecated-use');
const { writeAdministration } = require('../utils/administration.fixture');
const { FILES } = require('./administration.fixture');

const root = writeAdministration(FILES, 'no-unguarded-deprecated-use-');
const host = path.join(root, 'src/app/sw-host/index.js');
const child = path.join(root, 'src/app/sw-child/index.js');
const retired = path.join(root, 'src/app/sw-retired/index.js');

const oldBranch = "// @deprecated tag:v6.8.0 - x\nif (!Shopware.Feature.isActive('V6_8_0_0')) {";
const unguardedShape = "`if (!Shopware.Feature.isActive('V6_8_0_0')) { … }`";
const unsilencedShape = "`Shopware.Feature.silence('V6_8_0_0', () => { … })`";

/**
 * A test of the script of `sw-host`, with `body` as the body of one of its methods.
 */
function inMethod(body, filename = host) {
    return { filename, code: `export default {\n    methods: {\n        run() {\n${body}\n        },\n    },\n};` };
}

/**
 * A test of the script of `sw-host`, with `members` as its methods.
 */
function inMethods(members, filename = host) {
    return { filename, code: `export default {\n    methods: {\n${members}\n    },\n};` };
}

describe('no-unguarded-deprecated-use in scripts', () => {
    afterAll(() => {
        fs.rmSync(root, { recursive: true, force: true });
    });

    new RuleTester({
        languageOptions: {
            ecmaVersion: 2022,
            sourceType: 'module',
        },
    }).run('no-unguarded-deprecated-use', rule, {
        valid: [
            {
                name: 'a call in the old branch inside a silence of its major',
                ...inMethod(`${oldBranch}\nShopware.Feature.silence('V6_8_0_0', () => { this.onOldSave(); });\n}`),
            },
            {
                name: 'a read after an early exit of the major, inside a silence',
                ...inMethod(
                    "if (Shopware.Feature.isActive('V6_8_0_0')) { return; }\n" +
                        "return Shopware.Feature.silence('V6_8_0_0', () => this.oldTotal);",
                ),
            },
            {
                name: 'a call in an array callback inside a silence',
                ...inMethod(
                    `${oldBranch}\nShopware.Feature.silence('V6_8_0_0', () => { items.forEach(() => this.onOldSave()); });\n}`,
                ),
            },
            {
                name: 'a call in the body of a member marked deprecated for the same major',
                ...inMethods('/** @deprecated tag:v6.8.0 - x */\nrunOld() { this.onOldSave(); },'),
            },
            {
                name: 'a read in the accessor of a computed marked deprecated for the same major',
                code: 'export default { computed: { /** @deprecated tag:v6.8.0 - x */ old: { get() { return this.oldTotal; } } } };',
                filename: host,
            },
            {
                name: 'a call after an await in a branch that leaves the member',
                ...inMethods(
                    '/** @deprecated tag:v6.8.0 - x */\nasync runOld(list) { if (list) { await load(); return; } this.onOldSave(); },',
                ),
            },
            {
                name: 'a use of a later major inside a branch of an earlier one',
                ...inMethod(`${oldBranch}\nShopware.Feature.silence('V6_9_0_0', () => { this.onLaterSave(); });\n}`),
            },
            {
                name: 'a method handed on in the old branch, which only needs the branch',
                ...inMethod(`${oldBranch}\nload().then(this.onOldSave);\n}`),
            },
            {
                name: 'a file whose header marks it deprecated, inside a silence',
                filename: host,
                code: "/**\n * @sw-package framework\n * @deprecated tag:v6.8.0 - x\n */\nShopware.Feature.silence('V6_8_0_0', () => this.onOldSave());",
            },
            {
                name: 'a deprecated member without a guard, which states why under a disable comment',
                ...inMethod('this.onSearch(term);'),
            },
            {
                name: 'a member that is not deprecated',
                ...inMethod('this.onSave(); Shopware.Store.get("x");'),
            },
            {
                name: 'an override of the extend child without a guard',
                ...inMethod('this.onOldSave();', child),
            },
            {
                name: 'a file outside of every Administration with a snapshot',
                ...inMethod('this.onOldSave();', path.join(os.tmpdir(), 'outside', 'index.js')),
            },
        ],

        invalid: [
            {
                name: 'a call that runs in the major',
                ...inMethod('this.onOldSave();'),
                errors: [
                    {
                        messageId: 'unguarded',
                        data: { what: '`sw-host.onOldSave()`', version: 'v6.8.0', shape: unguardedShape },
                        line: 4,
                    },
                ],
            },
            {
                name: 'a read of a computed that runs in the major',
                ...inMethod('const total = this.oldTotal;'),
                errors: [
                    {
                        messageId: 'unguarded',
                        data: { what: '`sw-host.oldTotal`', version: 'v6.8.0', shape: unguardedShape },
                    },
                ],
            },
            {
                name: 'a method handed on in the major',
                ...inMethod('load().then(this.onOldSave);'),
                errors: [{ messageId: 'unguarded' }],
            },
            {
                name: 'a silence outside of a branch, which the major no longer silences',
                ...inMethod("Shopware.Feature.silence('V6_8_0_0', () => this.onOldSave());"),
                errors: [{ messageId: 'unguarded' }],
            },
            {
                name: 'a branch of a later major',
                ...inMethod(
                    "if (!Shopware.Feature.isActive('V6_9_0_0')) { Shopware.Feature.silence('V6_8_0_0', () => this.onOldSave()); }",
                ),
                errors: [{ messageId: 'unguarded' }],
            },
            {
                name: 'a branch of a named flag, which no major removes',
                ...inMethod(
                    "if (!Shopware.Feature.isActive('DOCUMENT_GENERATION_REWORK')) { Shopware.Feature.silence('V6_8_0_0', () => this.onOldSave()); }",
                ),
                errors: [{ messageId: 'unguarded' }],
            },
            {
                name: 'a call in the old branch that nothing silences',
                ...inMethod(`${oldBranch}\nthis.onOldSave();\n}`),
                errors: [
                    {
                        messageId: 'unsilenced',
                        data: { what: '`sw-host.onOldSave()`', version: 'v6.8.0', shape: unsilencedShape },
                    },
                ],
            },
            {
                name: 'a silence of another major',
                ...inMethod(`${oldBranch}\nShopware.Feature.silence('V6_9_0_0', () => this.onOldSave());\n}`),
                errors: [{ messageId: 'unsilenced' }],
            },
            {
                name: 'a callback that runs after the silence ended',
                ...inMethod(
                    `${oldBranch}\nShopware.Feature.silence('V6_8_0_0', () => { load().then(() => this.onOldSave()); });\n}`,
                ),
                errors: [{ messageId: 'unsilenced' }],
            },
            {
                name: 'a call after an await in a member marked deprecated',
                ...inMethods('/** @deprecated tag:v6.8.0 - x */\nasync runOld() { await load(); this.onOldSave(); },'),
                errors: [{ messageId: 'unsilenced' }],
            },
            {
                name: 'a call after an await in an async array callback of a member marked deprecated',
                ...inMethods(
                    '/** @deprecated tag:v6.8.0 - x */\nrunOld() { return items.map(async (item) => { await load(item); return this.onOldSave(); }); },',
                ),
                errors: [{ messageId: 'unsilenced' }],
            },
            {
                name: 'a read in a `get` outside of computed, which is no accessor of the marked member around it',
                ...inMethod('return { /** @deprecated tag:v6.8.0 - x */ total: { get() { return this.oldTotal; } } };'),
                errors: [{ messageId: 'unsilenced' }],
            },
            {
                name: 'a call of an injected service',
                ...inMethod('this.orderApi.toggle();'),
                errors: [
                    {
                        messageId: 'unguarded',
                        data: { what: '`orderService.toggle()`', version: 'v6.8.0', shape: unguardedShape },
                    },
                ],
            },
            {
                name: 'a call of a service from the container',
                ...inMethod("Shopware.Service('orderService').toggle();"),
                errors: [
                    {
                        messageId: 'unguarded',
                        data: { what: '`orderService.toggle()`', version: 'v6.8.0', shape: unguardedShape },
                    },
                ],
            },
            {
                name: 'a read of a deprecated member of the Shopware object',
                ...inMethod('Shopware.State.get("x");'),
                errors: [
                    { messageId: 'unguarded', data: { what: '`Shopware.State`', version: 'v6.8.0', shape: unguardedShape } },
                ],
            },
            {
                name: 'an inherited member and a $super call of the extend child',
                ...inMethod("this.$super('onOldSave'); return this.oldTotal;", child),
                errors: [
                    {
                        messageId: 'unguarded',
                        data: { what: '`sw-host.onOldSave()`', version: 'v6.8.0', shape: unguardedShape },
                    },
                    {
                        messageId: 'unguarded',
                        data: { what: '`sw-host.oldTotal`', version: 'v6.8.0', shape: unguardedShape },
                    },
                ],
            },
            {
                name: 'a use in a deprecated component, which still has to silence it',
                ...inMethod('Shopware.State.get("x");', retired),
                errors: [{ messageId: 'unsilenced' }],
            },
        ],
    });
});
