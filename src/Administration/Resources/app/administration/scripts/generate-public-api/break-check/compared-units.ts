/**
 * @sw-package framework
 *
 * The units of the base and the head commit side by side, as the rules compare them. A unit that only one commit
 * has stands beside nothing. So a rule about the names all units share still sees what a removed unit took with
 * it, and what a new one brings.
 */
import { FLAG_STATES, perState } from '../model/flag-states';
import type { FlagState } from '../model/flag-states';
import { sharedPlaces, withSharedPlaces } from './facts/member-facts';
import type { SharedMembers } from './facts/member-facts';
import { factsOf } from './facts/unit-facts';
import type { ChangedFacts, UnitFacts } from './facts/unit-facts';
import type { CheckedUnit, Units } from './units';

/**
 * @private
 *
 * One unit at both commits, with its facts in each flag state.
 *
 * - `unit`: the unit at the head commit, or at the base commit when the head has none.
 * - `wasPrivate`: a unit that was private at the base commit never was public API, and a new private one is none.
 * - `states`: the flag states that both commits have the unit in, and those that one of them has it in.
 */
export interface ComparedUnit extends ChangedFacts {
    unit: CheckedUnit;
    wasPrivate: boolean;
    states: { both: FlagState[]; either: FlagState[] };
}

const NO_FACTS = factsOf({ members: [], notes: [], sections: {} });

/**
 * The places of the shared names at a commit in a flag state: in every unit, and in the units that picked a name up
 * or dropped it with the change.
 */
interface SharedAt {
    all: SharedMembers;
    moved: SharedMembers;
}

function sharedAt(commit: Units, other: Units): Record<FlagState, SharedAt> {
    const units = [...commit.values()];

    return perState((state) => ({
        all: sharedPlaces(units.map(({ facts }) => ({ here: facts[state] }))),
        moved: sharedPlaces(units.map(({ id, facts }) => ({ here: facts[state], there: other.get(id)?.facts[state] }))),
    }));
}

function existsIn(unit: CheckedUnit | undefined, state: FlagState): boolean {
    return unit?.states[state] === true;
}

/** A unit finds a shared name in the units that took it over, and one that the commit does not have in every unit. */
function factsAt(unit: CheckedUnit | undefined, shared: Record<FlagState, SharedAt>): Record<FlagState, UnitFacts> {
    const own = unit?.facts ?? NO_FACTS;

    return perState((state) => {
        const { all, moved } = shared[state];

        return { ...own[state], reachable: withSharedPlaces(own[state].members, existsIn(unit, state) ? moved : all) };
    });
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
            states: {
                both: FLAG_STATES.filter((state) => existsIn(before, state) && existsIn(after, state)),
                either: FLAG_STATES.filter((state) => existsIn(before, state) || existsIn(after, state)),
            },
            baseFacts: factsAt(before, sharedAtBase),
            headFacts: factsAt(after, sharedAtHead),
        };
    });
}
