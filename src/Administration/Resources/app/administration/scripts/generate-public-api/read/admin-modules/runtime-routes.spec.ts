/**
 * @sw-package framework
 *
 * The routes of the snapshot against the routes the module factory builds when the modules of this checkout
 * register. The reader rebuilds the names and paths from the syntax of the manifests, so this is what shows
 * that it follows the factory.
 */
import fs from 'node:fs';
import path from 'node:path';
import type { FlagState } from '../../model/flag-states';
import { isKind } from '../../model/members';
import type { Member } from '../../model/members';
import type { ModuleUnit } from '../../model/model';
import { generateCurrentSnapshot } from '../../snapshot/committed-snapshot';
import { ADMINISTRATION_ROOT, currentMajorFlags } from '../../source/checkout';

/** What the spec reads of a route as the factory registers it. */
interface RuntimeRoute {
    name: string;
    path: string;
    alias?: string;
    component?: unknown;
    components?: { default?: unknown };
    redirect?: { name?: string } | string;
    meta?: { privilege?: string; parentPath?: string; appSystem?: { view?: string } };
    children?: RuntimeRoute[];
    isChildren?: boolean;
}

declare const Shopware: {
    Module: { getModuleRegistry: () => Map<string, { routes: Map<string, RuntimeRoute> }> };
    Application: { addServiceProvider: (name: string, provider: () => unknown) => unknown };
    Feature: { isActive: (flag: string) => boolean };
};

const MODULES_ROOT = path.join(ADMINISTRATION_ROOT, 'src/module');

/** The files of the modules call the privileges service while they load, and chain the calls that add a mapping. */
const PRIVILEGES = {
    addPrivilegeMappingEntry: (): unknown => PRIVILEGES,
    getPrivileges: (): string[] => [],
    getPrivilegesForAdminPrivilegeKeys: (): string[] => [],
    getPrivilegesMappings: (): unknown[] => [],
};

function registerEveryModule(): void {
    Shopware.Application.addServiceProvider('privileges', () => PRIVILEGES);

    fs.readdirSync(MODULES_ROOT)
        .flatMap((directory) => ['index.js', 'index.ts'].map((file) => path.join(MODULES_ROOT, directory, file)))
        .filter((file) => fs.existsSync(file))
        .forEach((file) => {
            // eslint-disable-next-line @typescript-eslint/no-require-imports -- the files are only known at runtime
            require(file);
        });
}

function text(value: unknown): string | null {
    return typeof value === 'string' ? value : null;
}

function parentsOf(routes: RuntimeRoute[], parent: string | null = null): [string, string | null][] {
    return routes.flatMap((route): [string, string | null][] => [
        [route.name, parent],
        ...parentsOf(route.children ?? [], route.name),
    ]);
}

/** One line per route with what the reader and the factory have to agree on. */
function described(route: Record<string, string | null>): string {
    return Object.entries(route)
        .map(([key, value]) => `${key}=${value ?? '-'}`)
        .join('  ');
}

/** The name, the path and the parent of a described route, which stand first in its line. */
function placeOf(route: string): string {
    return route.split('  ').slice(0, 3).join('  ');
}

function runtimeRoutes(routes: Map<string, RuntimeRoute>): string[] {
    const parents = new Map(parentsOf([...routes.values()].filter(({ isChildren }) => isChildren !== true)));

    return [...routes.values()]
        .map((route) =>
            described({
                name: route.name,
                path: route.path,
                parent: parents.get(route.name) ?? null,
                // The factory moves the component of a top-level route into `components`, and leaves a child as it is.
                component: text(route.components?.default ?? route.component),
                redirect: text(typeof route.redirect === 'object' ? route.redirect.name : route.redirect),
                alias: text(route.alias),
                privilege: text(route.meta?.privilege),
                parentPath: text(route.meta?.parentPath),
                appSystemView: text(route.meta?.appSystem?.view),
            }),
        )
        .sort();
}

function registryRoutes(module: string): Map<string, RuntimeRoute> {
    return Shopware.Module.getModuleRegistry().get(module)?.routes ?? new Map<string, RuntimeRoute>();
}

function snapshotRoutes({ members }: ModuleUnit, state: FlagState): string[] {
    return members
        .filter(isKind('route'))
        .filter(({ states }) => states[state])
        .map((route: Member<'route'>) =>
            described({
                name: route.name,
                path: route.path,
                parent: route.ancestors.at(-1) ?? null,
                component: route.component,
                redirect: route.redirect,
                alias: route.alias,
                privilege: route.privilege,
                parentPath: route.parentPath,
                appSystemView: route.appSystemView,
            }),
        )
        .sort();
}

describe('scripts/generate-public-api/read/admin-modules against the module factory', () => {
    let modules: ModuleUnit[];
    let state: FlagState;

    beforeAll(() => {
        registerEveryModule();
        modules = generateCurrentSnapshot().model.modules;
        state = currentMajorFlags().every((flag) => Shopware.Feature.isActive(flag)) ? 'major' : 'current';
    });

    it('lists every module that registers', () => {
        const registered = [...Shopware.Module.getModuleRegistry().keys()].sort();

        expect(modules.map(({ name }) => name).sort()).toEqual(registered);
    });

    it('gives every route the name, the path, the parent and the details it has in the registry', () => {
        const complete = modules.filter(({ notes }) => notes.length === 0);

        expect(complete.length).toBeGreaterThan(60);
        expect(Object.fromEntries(complete.map((unit) => [unit.name, snapshotRoutes(unit, state)]))).toEqual(
            Object.fromEntries(complete.map(({ name }) => [name, runtimeRoutes(registryRoutes(name))])),
        );
    });

    it('places no route where the registry has none for a module with a note about what it could not read', () => {
        const withNotes = modules.filter(({ notes }) => notes.length > 0);

        withNotes.forEach((unit) => {
            expect(runtimeRoutes(registryRoutes(unit.name)).map(placeOf)).toEqual(
                expect.arrayContaining(snapshotRoutes(unit, state).map(placeOf)),
            );
        });
    });
});
