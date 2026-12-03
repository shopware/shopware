/**
 * @sw-package framework
 *
 * What the break check reports for the filters, directives and ACL privileges that core registers: one that is
 * gone, new, announced, private or moved to another folder, a filter whose signature changes, and a privilege
 * that moves to another category or parent.
 */
import { buildModel } from '../../read/build-model';
import type { SourceTree } from '../../source/source-tree';
import { OPTIONS, treeOf } from '../../testing/example-components';
import { ACL_FILE, DIRECTIVE_FILE, exampleAcl, FILTER_FILE, registriesTree, role } from '../../testing/example-registries';
import { classifyChanges, explainChanges } from '../break-check';
import type { Finding } from '../finding';

function check(before: SourceTree, after: SourceTree): Finding[] {
    return classifyChanges(buildModel(before, OPTIONS), buildModel(after, OPTIONS));
}

/** One line per finding: its group, its rule and its element. */
function summary(findings: Finding[]): string[] {
    return findings.map(({ group, rule, element }) => `${group}  ${rule}  ${element}`);
}

/** The plugin code that the finding of a change shows. */
function example(before: SourceTree, after: SourceTree): string[] {
    const [finding] = explainChanges(buildModel(before, OPTIONS), buildModel(after, OPTIONS));

    return finding.detail.example?.lines ?? [];
}

function filters(...registrations: string[]): SourceTree {
    return registriesTree({ filters: registrations.join('\n') });
}

function directives(...registrations: string[]): SourceTree {
    return registriesTree({ directives: registrations.join('\n') });
}

const PRICE = "Shopware.Filter.register('price', (value: number, currency: string): string => `${value} ${currency}`);";
const UPPER = "Shopware.Filter.register('upper', (value: string): string => value.toUpperCase());";
const TOOLTIP = "Shopware.Directive.register('tooltip', { mounted() {} });";
const POPOVER = "Shopware.Directive.register('popover', { mounted() {} });";

describe('scripts/generate-public-api/break-check/break-check registry rules', () => {
    describe('a filter', () => {
        it('reports a removed filter as a break, with the plugin code that calls it', () => {
            const before = filters(UPPER, PRICE);
            const after = filters(UPPER);

            expect(check(before, after)).toEqual([
                {
                    group: 'Break',
                    rule: 'filter_missing',
                    element: 'filters:app/filter:price',
                    states: ['current', 'major'],
                    at: `${FILTER_FILE}:1`,
                    explanation:
                        "The filter price is gone, so plugin code that calls Shopware.Filter.getByName('price')() throws at runtime.",
                    fix: 'pattern "Removal". Keep the filter and mark it /** @deprecated tag:v6.8.0 - Will be removed. */.',
                },
            ]);
            expect(example(before, after)).toEqual(["const text = Shopware.Filter.getByName('price')(value, currency);"]);
        });

        it('reports a new filter as an addition', () => {
            expect(summary(check(filters(UPPER), filters(UPPER, PRICE)))).toEqual([
                'Addition  filter_added  filters:app/filter:price',
            ]);
        });

        it('reports a filter that becomes private as a break', () => {
            expect(summary(check(filters(PRICE), filters('/** @private */', PRICE)))).toEqual([
                'Break  visibility_became_private  filters:app/filter:price',
            ]);
        });

        it('reports nothing for a filter that moves to another folder', () => {
            const before = treeOf({ [FILTER_FILE]: `${UPPER}\n${PRICE}` });
            const after = treeOf({ [FILTER_FILE]: UPPER, 'src/module/sw-example/filter/price.filter.ts': PRICE });

            expect(check(before, after)).toEqual([]);
        });

        it('checks the parameters and the return type of a filter as those of a method', () => {
            const after = filters("Shopware.Filter.register('price', (value: number): number => value);");

            expect(check(filters(PRICE), after)).toMatchObject([
                {
                    group: 'Break',
                    rule: 'param_missing',
                    element: 'filters:app/filter:price/param:currency',
                    explanation:
                        "The parameter currency is gone, so the value that plugin calls of Shopware.Filter.getByName('price')() pass for it is ignored.",
                },
                {
                    group: 'Break',
                    rule: 'return_type_changed',
                    element: 'filters:app/filter:price',
                    explanation:
                        'The declared return type of the filter changed from string to number, so plugin code that uses the value of price may no longer fit.',
                },
            ]);
        });

        it('allows the removal of a filter that was announced in a released version', () => {
            const before = filters(UPPER, '/** @deprecated tag:v6.7.0 - Will be removed. */', PRICE);

            expect(summary(check(before, filters(UPPER)))).toEqual([
                'Allowed  deprecated_removal  filters:app/filter:price',
            ]);
        });
    });

    describe('a directive', () => {
        it('reports a removed directive as a break, with the plugin template that uses it', () => {
            const before = directives(TOOLTIP, POPOVER);
            const after = directives(TOOLTIP);

            expect(check(before, after)).toEqual([
                {
                    group: 'Break',
                    rule: 'directive_missing',
                    element: 'directives:app/directive:popover',
                    states: ['current', 'major'],
                    at: `${DIRECTIVE_FILE}:1`,
                    explanation:
                        'The directive popover is gone, so Vue no longer resolves v-popover in plugin templates, and the directive does nothing there.',
                    fix: 'pattern "Removal". Keep the directive and mark it /** @deprecated tag:v6.8.0 - Will be removed. */.',
                },
            ]);
            expect(example(before, after)).toEqual(['<div v-popover="value"></div>']);
        });

        it('reports a new directive as an addition', () => {
            expect(summary(check(directives(TOOLTIP), directives(TOOLTIP, POPOVER)))).toEqual([
                'Addition  directive_added  directives:app/directive:popover',
            ]);
        });
    });

    describe('a privilege', () => {
        const BOTH = [role('viewer'), role('editor')].join('\n');

        it('reports a removed role as a break, with a plugin role that depends on it', () => {
            const before = exampleAcl(BOTH);
            const after = exampleAcl(role('viewer'));

            expect(check(before, after)).toEqual([
                {
                    group: 'Break',
                    rule: 'privilege_missing',
                    element: 'acl:sw-example/privilege:example.editor',
                    states: ['current', 'major'],
                    at: `${ACL_FILE}:1`,
                    explanation:
                        'The privilege example.editor is gone, so plugin roles that name example.editor as a dependency no longer get its privileges, and the role editor no longer offers it.',
                    fix: 'pattern "Removal". Keep the privilege and mark it /** @deprecated tag:v6.8.0 - Will be removed. */.',
                },
            ]);
            expect(example(before, after)).toEqual([
                "Shopware.Service('privileges').addPrivilegeMappingEntry({",
                "    category: 'permissions',",
                '    parent: null,',
                "    key: 'my_plugin',",
                '    roles: {',
                '        viewer: {',
                "            privileges: ['my_plugin:read'],",
                "            dependencies: ['example.editor'],",
                '        },',
                '    },',
                '});',
            ]);
        });

        it('reports a new role as an addition', () => {
            expect(summary(check(exampleAcl(role('viewer')), exampleAcl(BOTH)))).toEqual([
                'Addition  privilege_added  acl:sw-example/privilege:example.editor',
            ]);
        });

        it('allows the removal of a role that was announced in a released version', () => {
            const before = exampleAcl(
                [role('viewer'), role('editor', '        /** @deprecated tag:v6.7.0 - Will be removed. */\n')].join('\n'),
            );

            expect(summary(check(before, exampleAcl(role('viewer'))))).toEqual([
                'Allowed  deprecated_removal  acl:sw-example/privilege:example.editor',
            ]);
        });

        it('tells that the role editor lists a privilege with a new parent under that parent', () => {
            const after = exampleAcl(role('viewer'), "category: 'permissions',\n    parent: 'settings',");

            expect(check(exampleAcl(role('viewer')), after)).toMatchObject([
                {
                    group: 'Info',
                    rule: 'privilege_parent_changed',
                    element: 'acl:sw-example/privilege:example.viewer',
                    explanation:
                        'The privilege example.viewer now has the parent settings instead of the parent examples, so the role editor lists it under another parent.',
                },
            ]);
        });

        /**
         * A privilege that moved to another category passed the check, although plugin entries of the old category
         * no longer extend it.
         * @regression
         * @see https://github.com/shopware/shopware/pull/23713
         */
        describe('that moves to another category', () => {
            const ADDITIONAL = "category: 'additional_permissions',\n    parent: 'examples',";

            function marker(version: string, group: string): string {
                return `/** @bc-change RegistryGroupChange version:${version} group:${group} */`;
            }

            /** The ACL file with one entry of the key `example` in the category, and the comment above the call. */
            function entryIn(category: string, comment = ''): string {
                return [
                    comment,
                    `Shopware.Service('privileges').addPrivilegeMappingEntry({ category: '${category}', parent: 'examples', key: 'example', roles: { viewer: {} } });`,
                ].join('\n');
            }

            /** @regression */
            it('reports it as a break, because plugin entries of the old category no longer extend it', () => {
                const after = exampleAcl(role('viewer'), ADDITIONAL);

                expect(check(exampleAcl(role('viewer')), after)).toMatchObject([
                    {
                        group: 'Break',
                        rule: 'privilege_category_changed',
                        element: 'acl:sw-example/privilege:example.viewer',
                        states: ['current', 'major'],
                        explanation:
                            'The privilege example.viewer is now in the category additional_permissions instead of permissions, so plugin entries with its key and the category permissions no longer extend it, and the privileges they add to example.viewer are not granted.',
                        fix: 'pattern "Category change". Keep the entry in the category permissions while v6.8.0.0 is off and mark it /** @bc-change RegistryGroupChange version:v6.8.0 group:additional_permissions */, and register it in additional_permissions only with the flag on.',
                    },
                ]);
            });

            /** @regression */
            it('allows the move that a marker on the role announced in a released version', () => {
                const before = exampleAcl(role('viewer', `        ${marker('v6.7.0', 'additional_permissions')}\n`));

                expect(summary(check(before, exampleAcl(role('viewer'), ADDITIONAL)))).toEqual([
                    'Allowed  announced_change  acl:sw-example/privilege:example.viewer',
                ]);
            });

            /** @regression */
            it('allows the move that a marker above the entry announced in a released version', () => {
                const before = registriesTree({ acl: entryIn('permissions', marker('v6.7.0', 'additional_permissions')) });
                const after = registriesTree({ acl: entryIn('additional_permissions') });

                expect(summary(check(before, after))).toEqual([
                    'Allowed  announced_change  acl:sw-example/privilege:example.viewer',
                ]);
            });

            /** @regression */
            it('allows a move behind the major flag that a marker for the major on the old entry announces', () => {
                const after = registriesTree({
                    acl: [
                        `if (!Shopware.Feature.isActive('v6.8.0.0')) {\n${entryIn('permissions', marker('v6.8.0', 'additional_permissions'))}\n}`,
                        `if (Shopware.Feature.isActive('v6.8.0.0')) {\n${entryIn('additional_permissions')}\n}`,
                    ].join('\n'),
                });

                expect(check(registriesTree({ acl: entryIn('permissions') }), after)).toMatchObject([
                    {
                        group: 'Allowed',
                        rule: 'announced_change',
                        element: 'acl:sw-example/privilege:example.viewer',
                        states: ['major'],
                    },
                    { group: 'Info', rule: 'bc_change_added', states: ['current'] },
                ]);
            });

            /** @regression */
            it('reports the move as a break when the marker names another category', () => {
                const before = exampleAcl(role('viewer', `        ${marker('v6.7.0', 'permissions')}\n`));

                expect(summary(check(before, exampleAcl(role('viewer'), ADDITIONAL)))).toEqual([
                    'Break  privilege_category_changed  acl:sw-example/privilege:example.viewer',
                ]);
            });

            /** @regression */
            it('compares no category that the snapshot cannot read', () => {
                const after = exampleAcl(role('viewer'), "category: CATEGORY,\n    parent: 'examples',");

                expect(check(exampleAcl(role('viewer')), after)).toEqual([]);
            });
        });

        it('reports nothing for a privilege that moves to the ACL folder of another module', () => {
            const entry =
                "Shopware.Service('privileges').addPrivilegeMappingEntry({ category: 'permissions', parent: null, key: 'example', roles: { viewer: {} } });";
            const before = treeOf({ [ACL_FILE]: entry });
            const after = treeOf({ 'src/module/sw-other/acl/index.js': entry });

            expect(check(before, after)).toEqual([]);
        });
    });
});
