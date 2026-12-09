/**
 * @sw-package framework
 *
 * What the break check compares about a unit in one flag state. Each part of a unit adds its facts here, so a
 * rule reads the same facts whatever it is about. A unit without a template, such as a service, has no blocks.
 */
import { perState } from '../../model/flag-states';
import type { FlagState } from '../../model/flag-states';
import type { UnitMembers } from '../../model/members';
import type { ComponentUnit } from '../../model/model';
import { blockStructureFactsOf } from './block-facts';
import type { BlockStructureFacts } from './block-facts';
import { memberFactsOf } from './member-facts';
import type { MemberFacts, MembersByKind } from './member-facts';

/**
 * @private
 *
 * What a unit holds by itself.
 */
export type OwnFacts = BlockStructureFacts & MemberFacts;

/**
 * @private
 *
 * What a rule compares: the facts of the unit, and in `reachable` where a plugin finds a name of each kind at the
 * commit. That is the unit itself, and for a kind whose names all units share also every other unit that has the
 * name as public API. For a name of the Extension SDK, another unit only counts when it holds the name at this
 * commit and not at the other one: a unit that drops such a name has not removed it when another unit picks it up.
 * For a unit that the commit does not have, it is every unit.
 */
export type UnitFacts = OwnFacts & { reachable: MembersByKind };

/**
 * @private
 *
 * The parts of a unit that facts are read from.
 */
export type FactSource = UnitMembers & Partial<Pick<ComponentUnit, 'blocks' | 'crossings'>>;

/**
 * @private
 *
 * The facts of the unit in each flag state.
 */
export function factsOf({ blocks = [], crossings = [], ...members }: FactSource): Record<FlagState, OwnFacts> {
    return perState((state) => ({
        ...blockStructureFactsOf({ blocks, crossings }, state),
        ...memberFactsOf(members, state),
    }));
}

/**
 * @private
 *
 * The facts of one unit in each flag state, at the base and at the head commit.
 */
export interface ChangedFacts {
    baseFacts: Record<FlagState, UnitFacts>;
    headFacts: Record<FlagState, UnitFacts>;
}
