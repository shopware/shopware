/**
 * @sw-package framework
 *
 * The routes of the snapshot against the routes the module factory builds when the modules of this checkout
 * register. The reader rebuilds the names and paths from the syntax of the manifests, so this is what shows
 * that it follows the factory. A manifest decides its routes while its file loads, so each flag state has a spec
 * file of its own, which sets the flags before the modules register.
 */
import fs from 'node:fs';
import path from 'node:path';
import { isSameFlag } from '../../../../feature-flags';
import type { FlagState } from '../../../model/flag-states';
import { isKind } from '../../../model/members';
import type { Member } from '../../../model/members';
import type { ModuleUnit } from '../../../model/model';
import { generateCurrentSnapshot } from '../../../snapshot/committed-snapshot';
import { ADMINISTRATION_ROOT, currentMajorFlags } from '../../../source/checkout';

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
};

/** What the feature service of the test environment reads, see `test/_setup/_mocks_/feature.service.mock.js`. */
const environment = globalThis as unknown as { activeFeatureFlags: string[] };

const MODULES_ROOT = path.join(ADMINISTRATION_ROOT, 'src/module');

/** The files of the modules call the privileges service while they load, and chain the calls that add a mapping. */
const PRIVILEGES = {
    addPrivilegeMappingEntry: (): unknown => PRIVILEGES,
    getPrivileges: (): string[] => [],
    getPrivilegesForAdminPrivilegeKeys: (): string[] => [],
    getPrivilegesMappings: (): unknown[] => [],
};

/** The flags of this run, with the major flags off in the current state and on in the major state. */
function flagsIn(state: FlagState): string[] {
    const majorFlags = currentMajorFlags();
    const others = environment.activeFeatureFlags.filter(
        (flag) => !majorFlags.some((majorFlag) => isSameFlag(flag, majorFlag)),
    );

    return state === 'major' ? [...others, ...majorFlags] : others;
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

/**
 * The routes of every module of the checkout by module, as the registry holds them once the modules registered
 * with the flags of `state`. The registry leaves out a module whose `flag` is off, so it is read with those flags.
 */
function registeredRoutes(state: FlagState): Record<string, string[]> {
    const defaults = environment.activeFeatureFlags;

    Shopware.Application.addServiceProvider('privileges', () => PRIVILEGES);
    environment.activeFeatureFlags = flagsIn(state);

    try {
        fs.readdirSync(MODULES_ROOT)
            .flatMap((directory) => ['index.js', 'index.ts'].map((file) => path.join(MODULES_ROOT, directory, file)))
            .filter((file) => fs.existsSync(file))
            .forEach((file) => {
                // eslint-disable-next-line @typescript-eslint/no-require-imports -- the files are only known at runtime
                require(file);
            });

        return Object.fromEntries(
            [...Shopware.Module.getModuleRegistry()].map(([name, { routes }]) => [name, runtimeRoutes(routes)]),
        );
    } finally {
        environment.activeFeatureFlags = defaults;
    }
}

/**
 * @private
 *
 * The routes of every module that exists in `state`, by module, once as the snapshot lists them and once as the
 * registry holds them, and the notes of the snapshot about routes it could not read.
 */
export interface RoutesInState {
    snapshot: Record<string, string[]>;
    registry: Record<string, string[]>;
    notes: string[];
}

/**
 * @private
 *
 * Registers every module of the checkout with the flags of `state`. A spec file calls it once, because a module
 * registers only once.
 */
export function routesIn(state: FlagState): RoutesInState {
    const registry = registeredRoutes(state);
    const modules = generateCurrentSnapshot().model.modules.filter(({ states }) => states[state]);

    return {
        snapshot: Object.fromEntries(modules.map((unit) => [unit.name, snapshotRoutes(unit, state)])),
        registry,
        notes: modules.flatMap(({ name, notes }) =>
            notes.filter((note) => note.startsWith('unresolved routes')).map((note) => `${name}: ${note}`),
        ),
    };
}
