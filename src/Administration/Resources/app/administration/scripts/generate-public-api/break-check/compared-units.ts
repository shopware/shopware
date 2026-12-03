/**
 * @sw-package framework
 *
 * The units of the base and the head commit side by side, as the rules compare them. A unit that only one commit
 * has stands beside nothing. So a rule about the names all units share still sees what a removed unit took with
 * it, and what a new one brings.
 */
import { FLAG_STATES, perState } from '../model/flag-states';
import type { FlagState } from '../model/flag-states';
import { membersOfAllUnits } from './facts/member-facts';
import type { MembersOfAllUnits } from './facts/member-facts';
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

function inAllUnits(units: Units): Record<FlagState, MembersOfAllUnits> {
    return perState((state) => membersOfAllUnits([...units.values()].map(({ facts }) => facts[state])));
}

function factsAt(unit: CheckedUnit | undefined, shared: Record<FlagState, MembersOfAllUnits>): Record<FlagState, UnitFacts> {
    const own = unit?.facts ?? NO_FACTS;

    return perState((state) => ({ ...own[state], reachable: { ...own[state].members, ...shared[state] } }));
}

function existsIn(unit: CheckedUnit | undefined, state: FlagState): boolean {
    return unit?.states[state] === true;
}

/**
 * @private
 *
 * Every unit of one of the commits, beside itself at the other one.
 */
export function comparedUnits(base: Units, head: Units): ComparedUnit[] {
    const sharedAtBase = inAllUnits(base);
    const sharedAtHead = inAllUnits(head);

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
