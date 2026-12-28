/**
 * @sw-package framework
 *
 * Builds one unit per registered module: its routes and navigation entries as members, where it is registered,
 * and whether it is public.
 */
import { byCodePoint } from '../../helpers/code-point-order';
import type { FlagContext } from '../../model/flag-states';
import type { ModuleUnit } from '../../model/model';
import type { SourceTree } from '../../source/source-tree';
import type { Declarations } from '../declarations';
import { Reading } from '../member-reading';
import { assertUniqueNames, registeredUnit, unitDoc } from '../registered-units';
import { moduleRegistrations } from './module-registry';
import type { ModuleRegistration } from './module-registry';
import { moduleNavigation, moduleRoutes, noteSpreads, optionString } from './routes';

/** `src/module/sw-order/index.js` gives `module/sw-order/module`, beside the reports of the components. */
function moduleReportFile(registeredIn: string): string {
    return registeredIn.replace(/^src\//, '').replace(/[^/]+$/, 'module');
}

function moduleUnit(registration: ModuleRegistration, declarations: Declarations, flags: FlagContext): ModuleUnit {
    const { name, manifest, holder } = registration;
    const reading = new Reading(manifest.source);

    noteSpreads(manifest.node, 'module', reading);

    const option = (key: string): string | null => optionString(manifest.node, key, 'module', reading);
    const routePrefix = {
        name: option('routePrefixName') ?? name.split('-').join('.'),
        path: option('routePrefixPath') ?? name.split('-').join('/'),
    };
    const members = [
        ...moduleRoutes(manifest.node, { reading, declarations, flags, prefix: routePrefix }),
        ...moduleNavigation(manifest.node, reading),
    ];

    return {
        ...registeredUnit(registration, { members, notes: reading.notes, sections: {}, doc: unitDoc(holder), home: null }),
        file: moduleReportFile(registration.registeredIn),
        type: option('type'),
        entity: option('entity'),
        title: option('title'),
        routePrefix,
    };
}

/**
 * @private
 *
 * The modules of the tree, sorted by id.
 */
export function moduleUnits(tree: SourceTree, declarations: Declarations, flags: FlagContext): ModuleUnit[] {
    const registrations = moduleRegistrations(tree, declarations, flags);

    assertUniqueNames('module', registrations);

    return registrations
        .map((registration) => moduleUnit(registration, declarations, flags))
        .sort((a, b) => byCodePoint(a.name, b.name));
}
