/**
 * @sw-package framework
 *
 * What the snapshot says about the filters, directives and ACL privileges that core registers: which calls
 * count, how their members read, what a comment hides, and what the generator cannot read.
 */
import type { SourceTree } from '../../source/source-tree';
import { snapshotOf } from '../../snapshot/snapshot';
import { OPTIONS, treeOf } from '../../testing/example-components';
import {
    ACL_FILE,
    ACL_REPORT,
    DIRECTIVE_FILE,
    DIRECTIVE_REPORT,
    exampleAcl,
    FILTER_FILE,
    FILTER_REPORT,
    registriesTree,
    role,
} from '../../testing/example-registries';

function files(tree: SourceTree): Record<string, string> {
    return snapshotOf(tree, OPTIONS).files;
}

/** The lines of the outline in a report, without the empty ones. */
function outline(tree: SourceTree, report: string): string[] {
    const [, block = ''] = /```text\n([\s\S]*?)\n```/.exec(files(tree)[report] ?? '') ?? [];

    return block.split('\n').filter((line) => line !== '');
}

function index(tree: SourceTree): Record<string, unknown> {
    return JSON.parse(files(tree)['index.json']) as Record<string, unknown>;
}

function filters(source: string): string[] {
    return outline(registriesTree({ filters: source }), FILTER_REPORT).slice(2);
}

function privileges(roles: string, entry?: string): string[] {
    return outline(exampleAcl(roles, entry), ACL_REPORT).slice(2);
}

describe('scripts/generate-public-api/read/registries/registry-units', () => {
    describe('the filters', () => {
        it('reports the filters of a folder with their signature, and lists them in the index', () => {
            const tree = registriesTree({
                filters: [
                    "Shopware.Filter.register('price', (value: number, currency: string = 'EUR'): string => `${value} ${currency}`);",
                    'function upper(value: string): string {',
                    '    return value.toUpperCase();',
                    '}',
                    "Shopware.Filter.register('upper', upper);",
                ].join('\n'),
            });

            expect(outline(tree, FILTER_REPORT)).toEqual([
                'filters app',
                `  source ${FILTER_FILE}`,
                'signatures',
                "  price(value: number, currency?: string = 'EUR'): string",
                '  upper(value: string): string',
            ]);
            expect(index(tree)).toMatchObject({
                filterFiles: { app: { file: 'app/filter', sources: [FILTER_FILE] } },
                filters: { price: ['app'], upper: ['app'] },
            });
        });

        it('marks a filter private with @private above its registration and keeps it out of the index', () => {
            const tree = registriesTree({
                filters: "/**\n * @private\n */\nShopware.Filter.register('price', (value: number) => value);",
            });

            expect(outline(tree, FILTER_REPORT).slice(2)).toEqual(['signatures', '  price(value: number): any  [private]']);
            expect(index(tree).filters).toEqual({});
        });

        it('notes a filter whose function the file does not declare', () => {
            expect(filters("import format from './format';\nShopware.Filter.register('price', format);")).toEqual([
                'signatures',
                '  price(...args: any[]): any',
                'notes',
                '  unresolved filters format',
            ]);
        });

        it('stops at a filter without a literal name, which the snapshot cannot name', () => {
            expect(() => files(registriesTree({ filters: 'Shopware.Filter.register(name, (value) => value);' }))).toThrow(
                `${FILTER_FILE}:1: a filter needs a literal name, so the snapshot can name it.`,
            );
        });

        it('stops at a filter that is registered twice', () => {
            const tree = treeOf({
                [FILTER_FILE]: "Shopware.Filter.register('price', (value) => value);",
                'src/app/filter/other.filter.ts': "Shopware.Filter.register('price', (value) => value);",
            });

            expect(() => files(tree)).toThrow(
                `The filter price is registered twice, in ${FILTER_FILE} and in src/app/filter/other.filter.ts.`,
            );
        });
    });

    describe('the directives', () => {
        it('reports the directives of a folder by name, and a private one with its marker', () => {
            const tree = registriesTree({
                directives: [
                    "Shopware.Directive.register('tooltip', { mounted() {} });",
                    '/** @private */',
                    "Shopware.Directive.register('responsive', { mounted() {} });",
                ].join('\n'),
            });

            expect(outline(tree, DIRECTIVE_REPORT)).toEqual([
                'directives app',
                `  source ${DIRECTIVE_FILE}`,
                'names',
                '  responsive  [private]',
                '  tooltip',
            ]);
            expect(index(tree)).toMatchObject({
                directiveFiles: { app: { file: 'app/directive', sources: [DIRECTIVE_FILE] } },
                directives: { tooltip: ['app'] },
            });
        });
    });

    describe('the ACL privileges', () => {
        it('reports every role of an entry as <key>.<role> with the category and the parent of the entry', () => {
            const tree = exampleAcl([role('viewer'), role('editor')].join('\n'));

            expect(outline(tree, ACL_REPORT)).toEqual([
                'acl sw-example',
                `  source ${ACL_FILE}`,
                'privileges',
                '  example.editor  category=permissions  parent=examples',
                '    privilege  example:read',
                '  example.viewer  category=permissions  parent=examples',
                '    privilege  example:read',
            ]);
            expect(index(tree)).toMatchObject({
                aclFiles: { 'sw-example': { file: 'module/sw-example/acl', sources: [ACL_FILE] } },
                privileges: { 'example.editor': ['sw-example'], 'example.viewer': ['sw-example'] },
            });
        });

        it('leaves out a parent that is null', () => {
            expect(privileges(role('viewer'), "category: 'additional_permissions',\n    parent: null,")).toEqual([
                'privileges',
                '  example.viewer  category=additional_permissions',
                '    privilege  example:read',
            ]);
        });

        it('reads @private and @deprecated above a role', () => {
            const roles = [
                role('viewer', '        /** @private */\n'),
                role('editor', '        /** @deprecated tag:v6.8.0 - Will be removed. */\n'),
            ].join('\n');

            expect(privileges(roles)).toEqual([
                'privileges',
                '  example.editor  category=permissions  parent=examples  [deprecated tag:v6.8.0]',
                '    privilege  example:read',
                '  example.viewer  category=permissions  parent=examples  [private]',
                '    privilege  example:read',
            ]);
        });

        /**
         * Plugin roles that depend on a core role lost rights unnoticed when the core role lost a dependency or a
         * privilege, because the snapshot did not list them.
         * @regression
         * @see https://github.com/shopware/shopware/pull/23713
         */
        describe('what a role selects and grants', () => {
            /** @regression */
            it('lists the dependencies and the privileges of a role sorted and once each, with their markers', () => {
                const roles = [
                    '        editor: {',
                    "            dependencies: ['example.viewer', 'other.viewer'],",
                    '            privileges: [',
                    "                'example:update',",
                    "                Shopware.Service('privileges').getPrivileges('media.viewer'),",
                    '                /** @deprecated tag:v6.8.0 - Will be removed. */',
                    "                'example:delete',",
                    "                'example:update',",
                    '            ],',
                    '        },',
                    "        viewer: { privileges: ['example:read'] },",
                ].join('\n');

                expect(privileges(roles)).toEqual([
                    'privileges',
                    '  example.editor  category=permissions  parent=examples',
                    '    dependency  example.viewer',
                    '    dependency  other.viewer',
                    '    privilege  example:delete  [deprecated tag:v6.8.0]',
                    '    privilege  example:update',
                    '    privilege  getPrivileges(media.viewer)',
                    '  example.viewer  category=permissions  parent=examples',
                    '    privilege  example:read',
                ]);
            });

            /** @regression */
            it('notes the items and the roles it cannot read', () => {
                const roles = [
                    "        editor: { dependencies: DEPENDENCIES, privileges: ['example:update', ...shared, privilegeOf('x')] },",
                    '        viewer: VIEWER,',
                ].join('\n');

                expect(privileges(roles)).toEqual([
                    'privileges',
                    '  example.editor  category=permissions  parent=examples',
                    '    privilege  example:update',
                    '  example.viewer  category=permissions  parent=examples',
                    'notes',
                    '  unresolved privileges ...shared',
                    '  unresolved privileges DEPENDENCIES',
                    '  unresolved privileges VIEWER',
                    "  unresolved privileges privilegeOf('x')",
                ]);
            });
        });

        it('reads @private above an entry, whether it starts the chain of calls or follows in it', () => {
            const tree = registriesTree({
                acl: [
                    '/** @private */',
                    "Shopware.Service('privileges').addPrivilegeMappingEntry({",
                    "    category: 'permissions', parent: null, key: 'first', roles: { viewer: {} },",
                    '})',
                    '    /** @private */',
                    '    .addPrivilegeMappingEntry({',
                    "        category: 'permissions', parent: null, key: 'second', roles: { viewer: {} },",
                    '    })',
                    '    .addPrivilegeMappingEntry({',
                    "        category: 'permissions', parent: null, key: 'third', roles: { viewer: {} },",
                    '    });',
                ].join('\n'),
            });

            expect(outline(tree, ACL_REPORT).slice(3)).toEqual([
                '  first.viewer  category=permissions  [private]',
                '  second.viewer  category=permissions  [private]',
                '  third.viewer  category=permissions',
            ]);
        });

        it('notes what it cannot read instead of guessing', () => {
            const tree = registriesTree({
                acl: [
                    "Shopware.Service('privileges').addPrivilegeMappingEntry({",
                    "    category: CATEGORY, parent: null, key: 'example',",
                    '    roles: { ...baseRoles, viewer: {} },',
                    '});',
                    "Shopware.Service('privileges').addPrivilegeMappingEntry({",
                    "    category: 'permissions', parent: null, key: 'other', roles: ROLES,",
                    '});',
                ].join('\n'),
            });

            expect(outline(tree, ACL_REPORT).slice(2)).toEqual([
                'privileges',
                '  example.viewer',
                'notes',
                '  unresolved privileges ...baseRoles',
                '  unresolved privileges CATEGORY',
                '  unresolved privileges ROLES',
            ]);
        });

        it('stops at an entry without a literal key, except in the privileges service, which passes on entries of apps', () => {
            const call = 'entries.forEach((entry) => this.addPrivilegeMappingEntry(entry));';

            expect(() => files(registriesTree({ acl: call }))).toThrow(
                `${ACL_FILE}:1: a privilege entry needs an object literal with a literal key, so the snapshot can name it.`,
            );
            expect(Object.keys(files(treeOf({ 'src/app/service/privileges.service.ts': call })))).toEqual(['index.json']);
        });
    });
});
