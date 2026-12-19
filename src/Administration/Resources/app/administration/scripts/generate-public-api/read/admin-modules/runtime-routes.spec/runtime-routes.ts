/**
 * @sw-package framework
 *
 * The routes and navigation ids of the snapshot against those the module factory registers when the modules of
 * this checkout register. The reader rebuilds the names and paths from the syntax of the manifests, so this is what shows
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
import { ADMINISTRATION_ROOT, currentSnapshotOptions } from '../../../source/checkout';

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

interface RuntimeModule {
    routes: Map<string, RuntimeRoute>;
    navigation?: { id?: string }[];
}

declare const Shopware: {
    Module: { getModuleRegistry: () => Map<string, RuntimeModule> };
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
    const { majorFlags } = currentSnapshotOptions();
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

    return [...routes.values()].map((route) =>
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
    );
}

function navigationLine(id: string): string {
    return `navigation=${id}`;
}

/** The lines of a module, the same way on both sides: its routes, then its navigation ids. */
function moduleLines(routes: string[], navigation: string[]): string[] {
    return [...routes.sort(), ...navigation.sort()];
}

function runtimeLines({ routes, navigation = [] }: RuntimeModule): string[] {
    return moduleLines(
        runtimeRoutes(routes),
        navigation.flatMap(({ id }) => (id === undefined ? [] : [navigationLine(id)])),
    );
}

function snapshotLines({ members }: ModuleUnit, state: FlagState): string[] {
    const existing = members.filter(({ states }) => states[state]);
    const routes = existing.filter(isKind('route')).map((route: Member<'route'>) =>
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
    );
    const navigation = existing.filter(isKind('navigation')).map(({ name }) => navigationLine(name));

    return moduleLines(routes, navigation);
}

/**
 * The routes and navigation ids of every module of the checkout by module, as the registry holds them once the
 * modules registered with the flags of `state`. The registry leaves out a module whose `flag` is off, so it is
 * read with those flags.
 */
function registeredLines(state: FlagState): Record<string, string[]> {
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
            [...Shopware.Module.getModuleRegistry()].map(([name, module]) => [name, runtimeLines(module)]),
        );
    } finally {
        environment.activeFeatureFlags = defaults;
    }
}

/**
 * @private
 *
 * The routes and navigation ids of every module that exists in `state`, by module, once as the snapshot lists
 * them and once as the registry holds them, and the notes of the snapshot about what it could not read.
 */
export interface ModulesInState {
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
export function modulesIn(state: FlagState): ModulesInState {
    const registry = registeredLines(state);
    const modules = generateCurrentSnapshot().model.modules.filter(({ states }) => states[state]);

    return {
        snapshot: Object.fromEntries(modules.map((unit) => [unit.name, snapshotLines(unit, state)])),
        registry,
        notes: modules.flatMap(({ name, notes }) =>
            notes.filter((note) => note.startsWith('unresolved ')).map((note) => `${name}: ${note}`),
        ),
    };
}

/**
 * @private
 *
 * What a developer does about a note, which the specs show when they fail for one.
 */
export const UNRESOLVED_HINT =
    'The generator cannot read these parts of a module manifest, so the routes or navigation ids in them are missing ' +
    'from the public API snapshot. Write the route or the navigation entry as an object literal in the manifest, ' +
    'without a spread, an imported object or a function that changes it. For a value that changes in the next ' +
    "major version, write `Shopware.Feature.isActive('<major flag>') ? <new> : <old>`. A path cannot be decided " +
    'that way on its own, so decide between two sets of routes or children with that check instead.';
