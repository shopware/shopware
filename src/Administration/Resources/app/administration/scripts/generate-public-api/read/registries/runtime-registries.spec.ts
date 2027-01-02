/**
 * @sw-package framework
 *
 * The filters, directives and ACL privileges of the snapshot against the registries once the Administration has
 * filled them: the filters and directives that the test setup registers as the app does, and the privileges that
 * the privileges service holds when every module of this checkout registers. The reader only sees the syntax of
 * the calls, so this is what shows that it finds all of them.
 */
import fs from 'node:fs';
import path from 'node:path';
import type { FlagState } from '../../model/flag-states';
import { isKind } from '../../model/members';
import type { Member } from '../../model/members';
import type { FolderUnit, Model } from '../../model/model';
import { generateCurrentSnapshot } from '../../snapshot/committed-snapshot';
import { ADMINISTRATION_ROOT, currentSnapshotOptions } from '../../source/checkout';

interface PrivilegeMapping {
    category: string;
    parent: string | null;
    key: string;
    roles: Record<string, { dependencies?: string[]; privileges?: (string | (() => string[]))[] }>;
}

declare const Shopware: {
    Filter: { getRegistry: () => Map<string, unknown> };
    Directive: { getDirectiveRegistry: () => Map<string, unknown> };
    Application: { addServiceProvider: (name: string, provider: () => unknown) => unknown };
    Feature: { isActive: (flag: string) => boolean };
};

const MODULES_ROOT = path.join(ADMINISTRATION_ROOT, 'src/module');

/** Registers every module with the privileges service of the Administration, which the spec then reads. */
function registerEveryModule(): { getPrivilegesMappings: () => PrivilegeMapping[] } {
    // eslint-disable-next-line @typescript-eslint/no-require-imports -- the service is loaded like the modules below
    const { default: PrivilegesService } = require(path.join(ADMINISTRATION_ROOT, 'src/app/service/privileges.service')) as {
        default: new () => { getPrivilegesMappings: () => PrivilegeMapping[] };
    };
    const privileges = new PrivilegesService();

    Shopware.Application.addServiceProvider('privileges', () => privileges);

    fs.readdirSync(MODULES_ROOT)
        .flatMap((directory) => ['index.js', 'index.ts'].map((file) => path.join(MODULES_ROOT, directory, file)))
        .filter((file) => fs.existsSync(file))
        .forEach((file) => {
            // eslint-disable-next-line @typescript-eslint/no-require-imports -- the files are only known at runtime
            require(file);
        });

    return privileges;
}

function membersIn(units: FolderUnit[], state: FlagState): Member[] {
    return units.flatMap(({ members }) => members.filter(({ states }) => states[state]));
}

function privilegeText(name: string, category: string | null, parent: string | null): string {
    return `${name}  category=${category ?? '-'}  parent=${parent ?? '-'}`;
}

/** What a role selects and grants. The service holds a `getPrivileges` call as a function, so it counts those. */
function roleText(name: string, dependencies: string[], privileges: string[], references: number): string {
    const sorted = (items: string[]) => [...new Set(items)].sort().join(', ');

    return `${name}  dependencies=${sorted(dependencies)}  privileges=${sorted(privileges)}  references=${references}`;
}

describe('scripts/generate-public-api/read/registries against the registries', () => {
    let model: Model;
    let state: FlagState;
    let mappings: PrivilegeMapping[];

    beforeAll(() => {
        mappings = registerEveryModule().getPrivilegesMappings();
        model = generateCurrentSnapshot().model;
        state = currentSnapshotOptions().majorFlags.every((flag) => Shopware.Feature.isActive(flag)) ? 'major' : 'current';
    });

    it('lists every filter of the filter registry', () => {
        expect(
            membersIn(model.folders.filters, state)
                .map(({ name }) => name)
                .sort(),
        ).toEqual([...Shopware.Filter.getRegistry().keys()].sort());
    });

    it('lists every directive of the directive registry', () => {
        expect(
            membersIn(model.folders.directives, state)
                .map(({ name }) => name)
                .sort(),
        ).toEqual([...Shopware.Directive.getDirectiveRegistry().keys()].sort());
    });

    it('lists every privilege of the privileges service with its category and parent', () => {
        const runtime = mappings.flatMap(({ key, category, parent, roles }) =>
            Object.keys(roles).map((role) => privilegeText(`${key}.${role}`, category, parent)),
        );

        expect(runtime.length).toBeGreaterThan(100);
        expect(
            membersIn(model.folders.acl, state)
                .filter(isKind('privilege'))
                .map(({ name, category, parent }) => privilegeText(name, category, parent))
                .sort(),
        ).toEqual(runtime.sort());
    });

    /**
     * Plugin roles that depend on a core role lost rights unnoticed when the core role lost a dependency or a
     * privilege, because the snapshot did not list them.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23713
     */
    it('lists what every role of the privileges service selects and grants', () => {
        const runtime = mappings.flatMap(({ key, roles }) =>
            Object.entries(roles).map(([role, { dependencies = [], privileges = [] }]) =>
                roleText(
                    `${key}.${role}`,
                    dependencies,
                    privileges.filter((privilege) => typeof privilege === 'string'),
                    privileges.filter((privilege) => typeof privilege === 'function').length,
                ),
            ),
        );

        expect(
            membersIn(model.folders.acl, state)
                .filter(isKind('privilege'))
                .map(({ name, dependencies, privileges }) => {
                    const references = privileges.filter((item) => item.name.startsWith('getPrivileges('));

                    return roleText(
                        name,
                        dependencies.map((item) => item.name),
                        privileges.filter((item) => !references.includes(item)).map((item) => item.name),
                        references.length,
                    );
                })
                .sort(),
        ).toEqual(runtime.sort());
    });
});
