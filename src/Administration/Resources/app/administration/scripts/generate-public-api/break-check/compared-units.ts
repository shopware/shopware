/**
 * @sw-package framework
 *
 * The units of the base and the head commit side by side, as the rules compare them. A unit that only one commit
 * has stands beside nothing. So a rule about the names all units share still sees what a removed unit took with
 * it, and what a new one brings.
 */
import { FLAG_STATES, perState } from '../model/flag-states';
import type { FlagState } from '../model/flag-states';
import { isSdkKind, SHARED_NAME_KINDS } from '../model/members';
import type { MarkerSources } from './announcements';
import { sharedPlaces, withSharedPlaces } from './facts/member-facts';
import type { SharedMembers } from './facts/member-facts';
import { factsOf } from './facts/unit-facts';
import type { ChangedFacts, UnitFacts } from './facts/unit-facts';
import type { CheckedUnit, Units } from './units';

/** @private */
export type UnitStates = Record<'both' | 'either' | 'gone' | 'added', FlagState[]>;

/**
 * @private
 *
 * One unit at both commits, with its facts in each flag state.
 *
 * - `unit`: the unit at the head commit, or at the base commit when the head has none.
 * - `wasPrivate`: a unit that was private at the base commit never was public API, and a new private one is none.
 * - `states`: the flag states by which of the commits has the unit in them.
 * - `markers`: the markers of the unit as a whole.
 */
export interface ComparedUnit extends ChangedFacts {
    unit: CheckedUnit;
    wasPrivate: boolean;
    states: UnitStates;
    markers: MarkerSources;
}

const NO_FACTS = factsOf({ members: [], notes: [], sections: {} });

const SDK_NAME_KINDS = SHARED_NAME_KINDS.filter(isSdkKind);

/** Where a unit finds the shared names at a commit in a flag state, see `UnitFacts`. */
interface SharedAt {
    present: SharedMembers;
    absent: SharedMembers;
}

function sharedAt(commit: Units, other: Units): Record<FlagState, SharedAt> {
    const units = [...commit.values()];

    return perState((state) => {
        const everywhere = sharedPlaces(
            units.map(({ facts, visibility }) => ({ here: facts[state], visibility })),
            SHARED_NAME_KINDS,
        );
        const movedSdkNames = sharedPlaces(
            units.map(({ id, facts, visibility }) => ({
                here: facts[state],
                there: other.get(id)?.facts[state],
                visibility,
            })),
            SDK_NAME_KINDS,
        );

        return { present: { ...everywhere, ...movedSdkNames }, absent: everywhere };
    });
}

/**
 * @private
 *
 * The markers of a unit as a whole, at both commits.
 */
export function unitMarkers(base: CheckedUnit | undefined, head: CheckedUnit | undefined): MarkerSources {
    return { base: () => base?.markers ?? [], head: head?.markers ?? [] };
}

function existsIn(unit: CheckedUnit | undefined, state: FlagState): boolean {
    return unit?.states[state] === true;
}

function factsAt(unit: CheckedUnit | undefined, shared: Record<FlagState, SharedAt>): Record<FlagState, UnitFacts> {
    const own = unit?.facts ?? NO_FACTS;

    return perState((state) => {
        const { present, absent } = shared[state];

        return { ...own[state], reachable: withSharedPlaces(own[state].members, existsIn(unit, state) ? present : absent) };
    });
}

/**
 * @private
 *
 * The flag states of a unit by where it exists: at both commits, at one of them, only at the base commit, which
 * lost it with the change, and only at the head commit.
 */
export function unitStates(base: CheckedUnit | undefined, head: CheckedUnit | undefined): UnitStates {
    const where = (matches: (atBase: boolean, atHead: boolean) => boolean): FlagState[] =>
        FLAG_STATES.filter((state) => matches(existsIn(base, state), existsIn(head, state)));

    return {
        both: where((atBase, atHead) => atBase && atHead),
        either: where((atBase, atHead) => atBase || atHead),
        gone: where((atBase, atHead) => atBase && !atHead),
        added: where((atBase, atHead) => atHead && !atBase),
    };
}

/**
 * @private
 *
 * Every unit of one of the commits, beside itself at the other one.
 */
export function comparedUnits(base: Units, head: Units): ComparedUnit[] {
    const sharedAtBase = sharedAt(base, head);
    const sharedAtHead = sharedAt(head, base);

    return [...new Map([...base, ...head]).values()].map((unit) => {
        const before = base.get(unit.id);
        const after = head.get(unit.id);

        return {
            unit,
            wasPrivate: (before ?? unit).visibility === 'private',
            states: unitStates(before, after),
            markers: unitMarkers(before, after),
            baseFacts: factsAt(before, sharedAtBase),
            headFacts: factsAt(after, sharedAtHead),
        };
    });
}
