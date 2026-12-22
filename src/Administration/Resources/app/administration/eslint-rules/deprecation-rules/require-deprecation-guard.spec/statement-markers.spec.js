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

const withStatementMarkers = [{ statementMarkers: true }];
const note = '// @deprecated tag:v6.9.0 - Removed with document generation v1.';
const statement = 'this.documentService.setListener(this.onDocumentEvent);';

ruleTester.run('require-deprecation-guard', rule, {
    valid: [
        {
            name: 'a note inside the branch the major removes',
            options: withStatementMarkers,
            code: `function load() {
                if (!Shopware.Feature.isActive('V6_9_0_0')) {
                    ${note}
                    ${statement}
                }
            }`,
        },
        {
            name: 'a note in the else of a branch the major takes',
            options: withStatementMarkers,
            code: `function load() {
                if (this.feature.isActive('v6.9.0.0')) {
                    this.load();
                } else {
                    ${note}
                    ${statement}
                }
            }`,
        },
        {
            name: 'a note after an early exit of the major',
            options: withStatementMarkers,
            code: `function load() {
                if (Shopware.Feature.isActive('V6_9_0_0')) {
                    return;
                }
                ${note}
                ${statement}
            }`,
        },
        {
            name: 'a note in a callback inside the branch the major removes',
            options: withStatementMarkers,
            code: `function load() {
                if (!Shopware.Feature.isActive('V6_9_0_0')) {
                    this.documents.forEach(() => {
                        ${note}
                        ${statement}
                    });
                }
            }`,
        },
        {
            name: 'a note directly inside a member marked for the same major',
            options: withStatementMarkers,
            code: `export default { methods: {
                /** @deprecated tag:v6.9.0 - Will be removed. */
                listen() {
                    Shopware.Feature.triggerDeprecationOrThrow('V6_9_0_0', 'listen() is deprecated.');
                    ${note}
                    ${statement}
                },
            } };`,
        },
        {
            name: 'a note in a callback inside a member marked for the same major',
            options: withStatementMarkers,
            code: `export default { methods: {
                /** @deprecated tag:v6.9.0 - Will be removed. */
                listen() {
                    Shopware.Feature.triggerDeprecationOrThrow('V6_9_0_0', 'listen() is deprecated.');
                    this.documents.forEach(() => {
                        ${note}
                        ${statement}
                    });
                },
            } };`,
        },
        {
            name: 'a note in an accessor of a computed marked for the same major',
            options: withStatementMarkers,
            code: `export default { computed: {
                /** @deprecated tag:v6.9.0 - Will be removed. */
                listener: {
                    get() {
                        Shopware.Feature.triggerDeprecationOrThrow('V6_9_0_0', 'listener is deprecated.');
                        ${note}
                        ${statement}
                        return this.onDocumentEvent;
                    },
                },
            } };`,
        },
        {
            name: 'a note in the function a wrapper wraps, in a member marked for the same major',
            options: withStatementMarkers,
            code: `export default { methods: {
                /** @deprecated tag:v6.9.0 - Will be removed. */
                onSearch: Shopware.Utils.debounce(function onSearch() {
                    Shopware.Feature.triggerDeprecationOrThrow('V6_9_0_0', 'onSearch() is deprecated.');
                    ${note}
                    ${statement}
                }, 300),
            } };`,
        },
        {
            name: 'a note in a method of a class marked for the same major',
            options: withStatementMarkers,
            code: `/** @deprecated tag:v6.9.0 - Will be removed. */
            export class Listener {
                listen() {
                    Shopware.Feature.triggerDeprecationOrThrow('V6_9_0_0', 'Listener is deprecated.');
                    ${note}
                    ${statement}
                }
            }`,
        },
        {
            name: 'a note above the branch, which marks the branch',
            options: withStatementMarkers,
            code: `function load() {
                ${note}
                if (!Shopware.Feature.isActive('V6_9_0_0')) {
                    ${statement}
                }
            }`,
        },
        {
            name: 'a note above a guard of a deprecated argument shape',
            options: withStatementMarkers,
            code: `export function format(value) {
                // @deprecated tag:v6.8.0 - Remove the string form.
                if (typeof value === 'string') { ${guard} }
                return value;
            }`,
        },
        {
            name: 'a note above a local function, whose guard the declaration check requires',
            options: withStatementMarkers,
            code: `function load() {
                ${deprecated}
                const legacy = () => { ${guard} };
                return legacy;
            }`,
        },
        {
            name: 'a note above a member the constructor declares',
            options: withStatementMarkers,
            code: `export class Generator {
                constructor() {
                    ${deprecated}
                    this.productIds = [];
                }
            }`,
        },
        {
            name: 'a note above a statement that nothing removes while the check is off',
            code: `function load() {
                ${note}
                ${statement}
            }`,
        },
        {
            name: 'a note at the top level of the file',
            options: withStatementMarkers,
            code: `${note}\nShopware.Component.register('sw-old', () => import('./sw-old'));`,
        },
    ],

    invalid: [
        {
            name: 'a note above a statement that nothing removes',
            options: withStatementMarkers,
            code: `export default { methods: { createdComponent() {
                ${note}
                ${statement}
            } } };`,
            errors: [
                {
                    messageId: 'statementMarkerRemovesNothing',
                    data: { announced: 'v6.9.0', flag: 'V6_9_0_0' },
                    line: 2,
                },
            ],
        },
        {
            name: 'a note after an early exit of a named flag, which the major does not remove',
            options: withStatementMarkers,
            code: `function load() {
                if (Shopware.Feature.isActive('DOCUMENT_GENERATION_REWORK')) {
                    return;
                }
                ${note}
                ${statement}
            }`,
            errors: [{ messageId: 'statementMarkerRemovesNothing', data: { announced: 'v6.9.0', flag: 'V6_9_0_0' } }],
        },
        {
            name: 'a note above a statement in a member that is not deprecated',
            options: withStatementMarkers,
            code: `export class Generator {
                generate() {
                    ${note}
                    ${statement}
                }
            }`,
            errors: [{ messageId: 'statementMarkerRemovesNothing' }],
        },
        {
            name: 'a note of a later major inside a branch of an earlier one',
            options: withStatementMarkers,
            code: `function load() {
                if (!Shopware.Feature.isActive('V6_8_0_0')) {
                    ${note}
                    ${statement}
                }
            }`,
            errors: [{ messageId: 'statementMarkerVersion', data: { announced: 'v6.9.0', version: 'v6.8.0' } }],
        },
        {
            name: 'a note of an earlier major inside a branch of a later one',
            options: withStatementMarkers,
            code: `function load() {
                if (!Shopware.Feature.isActive('V6_9_0_0')) {
                    // @deprecated tag:v6.8.0 - x
                    ${statement}
                }
            }`,
            errors: [{ messageId: 'statementMarkerVersion', data: { announced: 'v6.8.0', version: 'v6.9.0' } }],
        },
        {
            name: 'a note inside a member marked for another major',
            options: withStatementMarkers,
            code: `export default { methods: {
                ${deprecated}
                listen() {
                    ${guard}
                    ${note}
                    ${statement}
                },
            } };`,
            errors: [{ messageId: 'statementMarkerVersion', data: { announced: 'v6.9.0', version: 'v6.8.0' } }],
        },
        {
            name: 'a note in a callback inside a member marked for another major',
            options: withStatementMarkers,
            code: `export default { methods: {
                ${deprecated}
                listen() {
                    ${guard}
                    this.documents.forEach(() => {
                        ${note}
                        ${statement}
                    });
                },
            } };`,
            errors: [{ messageId: 'statementMarkerVersion', data: { announced: 'v6.9.0', version: 'v6.8.0' } }],
        },
    ],
});

new RuleTester({
    languageOptions: { parser: require('@typescript-eslint/parser'), ecmaVersion: 2022, sourceType: 'module' },
}).run('require-deprecation-guard (TypeScript)', rule, {
    valid: [
        {
            name: 'a note inside a branch behind a non-null assertion',
            options: withStatementMarkers,
            code: `function load(): void {
                if (!this.feature!.isActive('v6.9.0.0')) {
                    ${note}
                    ${statement}
                }
            }`,
        },
    ],
    invalid: [
        {
            name: 'a note above a statement in a typed callback',
            options: withStatementMarkers,
            code: `function load(): Promise<void> {
                return this.repository.search(this.criteria).then((entries: Entry[]) => {
                    // @deprecated tag:v6.8.0 - Kept in sync only so total stays usable until it is removed.
                    this.total = entries.length as number;
                });
            }`,
            errors: [{ messageId: 'statementMarkerRemovesNothing', data: { announced: 'v6.8.0', flag: 'V6_8_0_0' } }],
        },
    ],
});
