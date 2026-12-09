/**
 * @sw-package framework
 *
 * Prints `index.json` for tools: the components with their file, visibility, parent and block names, the
 * services and stores with their file and visibility, and the position identifiers and data sets with the
 * components that offer them.
 */
import { byCodePoint } from '../helpers/code-point-order';
import { isKind, isPublicApi, SDK_KINDS } from '../model/members';
import type { MemberKind } from '../model/members';
import type { Model } from '../model/model';
import { registeredIndexEntries } from './print-registered-reports';

/** Every member of the kind that is public API, by its name, with the components that have it. */
function componentsByMember(model: Model, kind: MemberKind): Record<string, string[]> {
    const components = new Map<string, Set<string>>();

    model.components.forEach((unit) =>
        unit.members
            .filter(isKind(kind))
            .filter((member) => isPublicApi(member, unit.visibility))
            .forEach(({ name }) => components.set(name, (components.get(name) ?? new Set()).add(unit.name))),
    );

    return Object.fromEntries(
        [...components].sort(([a], [b]) => byCodePoint(a, b)).map(([name, units]) => [name, [...units].sort(byCodePoint)]),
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
            ...Object.fromEntries(
                Object.entries(SDK_KINDS).map(([kind, key]) => [key, componentsByMember(model, kind as MemberKind)]),
            ),
        },
        null,
        4,
    )}\n`;
}
