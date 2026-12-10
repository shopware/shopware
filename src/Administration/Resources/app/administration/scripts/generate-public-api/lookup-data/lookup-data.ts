/**
 * @sw-package framework
 *
 * The names of the Administration as plugin code looks them up: per unit and name, whether the name exists now,
 * whether it is private, and what the next major does to it. The extension tooling writes it to a file that an
 * ESLint rule reads, so a plugin learns before the update which of its uses the next major breaks.
 */
import type { Marker } from '../../../eslint-rules/deprecation-rules/utils/api-markers';
import { announcesRemoval } from '../break-check/announcements';
import { explainFlagDelta } from '../break-check/break-check';
import type { OwnFacts } from '../break-check/facts/unit-facts';
import type { ExplainedFinding } from '../break-check/finding';
import { checkedUnits } from '../break-check/units';
import type { CheckedUnit } from '../break-check/units';
import type { FlagContext } from '../model/flag-states';
import type { Member } from '../model/members';
import type { Model } from '../model/model';
import type { SourceLine } from '../model/source-line';

/**
 * @private
 *
 * What the next major does to an element, as one sentence for the plugin developer. `at` is the line where the
 * core declares the element or its marker. `mentions` limits the change to a use that names this identifier,
 * such as a scope variable of a block.
 */
export interface TargetChange {
    rule: string;
    text: string;
    at?: string;
    mentions?: string;
}

/**
 * @private
 *
 * One element under a name. `kind` is `block` or the kind of a member, such as `method` or `computed`.
 */
export interface LookupElement {
    kind: string;
    existsNow: boolean;
    isPrivate: boolean;
    inTarget: TargetChange[];
}

/**
 * @private
 *
 * One unit with its elements by name. A name can stand for several elements, such as a method and a block.
 */
export interface LookupUnit {
    isPrivate: boolean;
    existsNow: boolean;
    inTarget: TargetChange[];
    elements: Record<string, LookupElement[]>;
}

const SHARED_LOOKUP_KINDS = [
    'snippet',
    'position',
    'dataset',
] as const;

type SharedLookupKind = (typeof SHARED_LOOKUP_KINDS)[number];

/**
 * @private
 *
 * `units` by their ids, such as `component:sw-order-detail`. `shared` holds the names that plugin code uses
 * without a unit, merged over every unit that has them.
 */
export interface LookupData {
    version: 1;
    majorFlag: string;
    majorVersion: string;
    units: Record<string, LookupUnit>;
    shared: Record<SharedLookupKind, Record<string, LookupElement>>;
}

/** A record without the keys of `Object.prototype`, so a member named `constructor` is a name like any other. */
function emptyRecord<Value>(): Record<string, Value> {
    return Object.create(null) as Record<string, Value>;
}

function isSharedKind(kind: string): kind is SharedLookupKind {
    return (SHARED_LOOKUP_KINDS as readonly string[]).includes(kind);
}

function lineOf(at: SourceLine | undefined): string | undefined {
    return at && `${at.file}:${at.line}`;
}

/** A marker is due when it names the next major or an earlier version. */
function dueMarker(markers: Marker[], { majorVersion }: FlagContext): Marker | undefined {
    const [nextMajor, nextMinor] = majorVersion.slice(1).split('.').map(Number);

    return markers.filter(announcesRemoval).find(({ version }) => {
        const [major, minor] = version.slice(1).split('.').map(Number);

        return major < nextMajor || (major === nextMajor && minor <= nextMinor);
    });
}

function markerChange(subject: string, markers: Marker[], at: SourceLine | undefined, flags: FlagContext) {
    const marker = dueMarker(markers, flags);

    return marker === undefined
        ? []
        : [
              {
                  rule: 'deprecated_removal',
                  text: `${subject} carries @deprecated tag:${marker.version}, so it goes away with ${flags.majorVersion}.`,
                  ...(at === undefined ? {} : { at: lineOf(at) }),
              },
          ];
}

/** An element in both flag states, keyed by its kind and name. */
interface Seen {
    kind: string;
    name: string;
    current?: { isPrivate: boolean; markers: Marker[]; at?: SourceLine };
    major: boolean;
}

function elementsOf(unit: CheckedUnit): Seen[] {
    const seen = new Map<string, Seen>();
    const note = (kind: string, name: string, state: 'current' | 'major', place: NonNullable<Seen['current']>) => {
        const key = `${kind}\n${name}`;
        const known = seen.get(key) ?? { kind, name, major: false };

        seen.set(key, state === 'major' ? { ...known, major: true } : { ...known, current: place });
    };
    const read = (facts: OwnFacts, state: 'current' | 'major') => {
        Object.values(facts.members).forEach((byName: ReadonlyMap<string, Member[]>) =>
            byName.forEach((places, name) =>
                note(places[0].kind, name, state, {
                    isPrivate: places.every(({ isPrivate }) => isPrivate),
                    markers: places.flatMap(({ markers }) => markers),
                    at: places[0].at,
                }),
            ),
        );
        facts.blocks.forEach((block, name) =>
            note('block', name, state, { isPrivate: false, markers: block.deprecations, at: block.at }),
        );
    };

    if (unit.states.current) {
        read(unit.facts.current, 'current');
    }

    if (unit.states.major) {
        read(unit.facts.major, 'major');
    }

    return [...seen.values()];
}

/** The id of the element below its unit, and the scope variable that a change below the element is about. */
function elementOf(id: string): { element: string; mentions?: string } {
    const { element = id, below, name } = /^(?<element>.+?)(?:\/(?<below>[a-z]+):(?<name>[^/]*))?$/.exec(id)?.groups ?? {};

    return below === 'scope' ? { element, mentions: name } : { element };
}

/** The changes of the flag delta by unit id and by element id below it, `''` for the unit as a whole. */
function deltaByElement(findings: ExplainedFinding[], unitIds: ReadonlySet<string>) {
    const byUnit = new Map<string, Map<string, TargetChange[]>>();
    const unitIdOf = (element: string): string | undefined => {
        const ends = [...element.matchAll(/\//g)].map(({ index }) => index).reverse();

        return [element.length, ...ends].map((end) => element.slice(0, end)).find((prefix) => unitIds.has(prefix));
    };

    findings
        .filter(({ group }) => group === 'Break' || group === 'Allowed' || group === 'Private')
        .forEach(({ rule, explanation, at, element }) => {
            const unitId = unitIdOf(element);

            if (unitId === undefined) {
                return;
            }

            const below = element.slice(unitId.length + 1);
            const { element: id, mentions } = below === '' ? { element: '' } : elementOf(below);
            const changes = byUnit.get(unitId) ?? new Map<string, TargetChange[]>();

            changes.set(id, [
                ...(changes.get(id) ?? []),
                {
                    rule,
                    text: explanation,
                    ...(at === undefined ? {} : { at }),
                    ...(mentions === undefined ? {} : { mentions }),
                },
            ]);
            byUnit.set(unitId, changes);
        });

    return byUnit;
}

function lookupElement(seen: Seen, unitPrivate: boolean, changes: TargetChange[], flags: FlagContext): LookupElement {
    const { kind, name, current, major } = seen;
    const isPrivate = unitPrivate || current?.isPrivate === true;
    const subject = `The ${kind} ${name}`;
    const inTarget =
        current === undefined
            ? []
            : [...changes, ...(major ? markerChange(subject, current.markers, current.at, flags) : [])];

    return { kind, existsNow: current !== undefined, isPrivate, inTarget };
}

/** A unit that the major state lacks and the flag delta does not report as a whole, such as a component. */
function unitChanges(unit: CheckedUnit, changes: TargetChange[], flags: FlagContext): TargetChange[] {
    if (!unit.states.current || changes.length > 0) {
        return changes;
    }

    const subject = `The ${unit.kind} ${unit.name}`;
    const announced = markerChange(subject, unit.markers, unit.at, flags);

    if (announced.length > 0 || unit.states.major) {
        return announced;
    }

    return [{ rule: `${unit.kind}_missing`, text: `${subject} is gone with ${flags.majorFlag} on.` }];
}

function sameChange(a: TargetChange, b: TargetChange): boolean {
    return a.rule === b.rule && a.text === b.text && a.mentions === b.mentions;
}

/** A name that several units have, such as a position that an extend child inherits, is one shared element. */
function mergeShared(known: LookupElement | undefined, element: LookupElement): LookupElement {
    if (known === undefined) {
        return element;
    }

    return {
        kind: known.kind,
        existsNow: known.existsNow || element.existsNow,
        isPrivate: known.isPrivate && element.isPrivate,
        inTarget: [
            ...known.inTarget,
            ...element.inTarget.filter((change) => !known.inTarget.some((other) => sameChange(change, other))),
        ],
    };
}

/**
 * @private
 *
 * The lookup data of a model. What the next major does to a name comes from the rules of the break check between
 * the two flag states, see `explainFlagDelta`, and from `@deprecated` markers that name the next major or an
 * earlier version on what the major state keeps.
 */
export function lookupDataOf(model: Model): LookupData {
    const units = checkedUnits(model);
    const delta = deltaByElement(explainFlagDelta(model), new Set(units.keys()));
    const data: LookupData = {
        version: 1,
        majorFlag: model.flags.majorFlag,
        majorVersion: model.flags.majorVersion,
        units: emptyRecord(),
        shared: { snippet: emptyRecord(), position: emptyRecord(), dataset: emptyRecord() },
    };

    units.forEach((unit) => {
        const changes = delta.get(unit.id) ?? new Map<string, TargetChange[]>();
        const isPrivate = unit.visibility === 'private';
        const elements = emptyRecord<LookupElement[]>();

        elementsOf(unit).forEach((seen) => {
            const element = lookupElement(seen, isPrivate, changes.get(`${seen.kind}:${seen.name}`) ?? [], model.flags);

            if (isSharedKind(seen.kind)) {
                const shared = data.shared[seen.kind];

                shared[seen.name] = mergeShared(shared[seen.name], {
                    ...element,
                    isPrivate: seen.current?.isPrivate === true,
                });

                return;
            }

            elements[seen.name] = [...(elements[seen.name] ?? []), element];
        });

        data.units[unit.id] = {
            isPrivate,
            existsNow: unit.states.current,
            inTarget: unitChanges(unit, changes.get('') ?? [], model.flags),
            elements,
        };
    });

    return data;
}
