/**
 * @sw-package framework
 *
 * Prints `index.json` for tools: the components with their file, visibility, parent and block names, the
 * services, stores and modules with their file and visibility, the folders of snippets, filters, directives
 * and privileges with their file, and the names that all units share, such as position identifiers, routes,
 * snippet keys and filters, with the units that hold them.
 */
import { byCodePoint } from '../helpers/code-point-order';
import { isKind, isPublicApi, SHARED_NAME_KINDS, SHARED_NAMES } from '../model/members';
import type { SharedNameKind } from '../model/members';
import type { Model } from '../model/model';
import { registeredIndexEntries, registeredUnits } from './print-registered-reports';
import { allFolderUnits, folderIndexEntries } from './print-folder-reports';

/** Every member of the kind that is public API, by its name, with the units that have it. */
function unitsByMember(model: Model, kind: SharedNameKind): Record<string, string[]> {
    const holders = new Map<string, Set<string>>();

    [...model.components, ...registeredUnits(model), ...allFolderUnits(model)].forEach((unit) =>
        unit.members
            .filter(isKind(kind))
            .filter((member) => isPublicApi(member, unit.visibility))
            .forEach(({ name }) => holders.set(name, (holders.get(name) ?? new Set()).add(unit.name))),
    );

    return Object.fromEntries(
        [...holders].sort(([a], [b]) => byCodePoint(a, b)).map(([name, units]) => [name, [...units].sort(byCodePoint)]),
    );
}

/** @private */
export function printIndex(model: Model): string {
    const entries = model.components.map((unit): [string, object] => [
        unit.name,
        {
            file: unit.file,
            visibility: unit.visibility,
            extends: unit.extends,
            blocks: [...new Set(unit.blocks.map((block) => block.name))].sort(byCodePoint),
        },
    ]);

    return `${JSON.stringify(
        {
            components: Object.fromEntries(entries),
            ...registeredIndexEntries(model),
            ...folderIndexEntries(model),
            ...Object.fromEntries(
                SHARED_NAME_KINDS.map((kind) => [SHARED_NAMES[kind].indexKey, unitsByMember(model, kind)]),
            ),
        },
        null,
        4,
    )}\n`;
}
