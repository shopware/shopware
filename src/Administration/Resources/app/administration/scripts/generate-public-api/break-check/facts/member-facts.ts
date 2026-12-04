/**
 * @sw-package framework
 *
 * What the break check compares about the members of a unit in one flag state.
 */
import type { FlagState } from '../../model/flag-states';
import { isKind, isTemplateMember, KINDS, MEMBER_KINDS, memberId, namePath, SDK_KINDS } from '../../model/members';
import type { UnitMembers, Member, MemberKind, SdkKind } from '../../model/members';
import type { ComponentUnit } from '../../model/model';
import type { SourceLine } from '../../model/source-line';

/**
 * @private
 *
 * The members of each kind by their name. A slot or a ref that the template has in several places has
 * one entry with all of them.
 */
export type MembersByKind = { [Kind in MemberKind]: ReadonlyMap<string, Member<Kind>[]> };

/**
 * @private
 *
 * The members of the kinds whose names all units share, with their places in several units.
 */
export type SharedMembers = Pick<MembersByKind, SdkKind>;

const SHARED_KINDS = Object.keys(SDK_KINDS) as SdkKind[];

function perSharedKind(build: (kind: SdkKind) => ReadonlyMap<string, Member[]>): SharedMembers {
    return Object.fromEntries(SHARED_KINDS.map((kind) => [kind, build(kind)])) as SharedMembers;
}

/**
 * @private
 *
 * `sections` are the lines of the places that declare the members of a kind.
 */
export interface MemberFacts {
    members: MembersByKind;
    sections: UnitMembers['sections'];
}

/**
 * @private
 *
 * The line a finding about a member that is gone points to: the option that held it, which has no line for a
 * member of the template.
 */
export function sectionLine(member: Member, { sections }: MemberFacts): SourceLine | undefined {
    return isTemplateMember(member) ? undefined : sections[member.kind];
}

/** The members of the kind by their name, each with all its places. */
function placesOf<Kind extends MemberKind>(members: Member[], kind: Kind): ReadonlyMap<string, Member<Kind>[]> {
    const places = new Map<string, Member<Kind>[]>();

    members.forEach((member) => {
        if (member.kind === kind) {
            places.set(member.name, [...(places.get(member.name) ?? []), member as Member<Kind>]);
        }
    });

    return places;
}

/**
 * @private
 *
 * The members of the unit that exist in `state`.
 */
export function memberFactsOf(unit: UnitMembers, state: FlagState): MemberFacts {
    const existing = unit.members.filter(({ states }) => states[state]);

    return {
        members: Object.fromEntries(KINDS.map((kind) => [kind, placesOf(existing, kind)])) as MembersByKind,
        sections: unit.sections,
    };
}

/**
 * @private
 *
 * The places of the shared names that a unit holds at one commit, `here`, and does not hold at the other, `there`.
 * Without `there`, all of them.
 */
export function sharedPlaces(units: { here: MemberFacts; there?: MemberFacts }[]): SharedMembers {
    const members = units.flatMap(({ here, there }) =>
        SHARED_KINDS.flatMap((kind): Member[] =>
            [...here.members[kind]].flatMap(([name, places]): Member[] => (there?.members[kind].has(name) ? [] : places)),
        ),
    );

    return perSharedKind((kind) => placesOf(members, kind));
}

function joinedPlaces<Kind extends MemberKind>(
    own: ReadonlyMap<string, Member<Kind>[]>,
    others: ReadonlyMap<string, Member<Kind>[]>,
): ReadonlyMap<string, Member<Kind>[]> {
    const places = new Map(own);

    others.forEach((members, name) => places.set(name, [...new Set([...(own.get(name) ?? []), ...members])]));

    return places;
}

/**
 * @private
 *
 * The members of a unit, and for the shared kinds also the places of `others`. The places of the unit come first.
 */
export function withSharedPlaces(members: MembersByKind, others: SharedMembers): MembersByKind {
    return { ...members, ...perSharedKind((kind) => joinedPlaces<MemberKind>(members[kind], others[kind])) };
}

/** A data key is overridden as a whole: a child that declares `pagination` drops every `pagination.*` it inherits. */
function overrideId(member: Member): string {
    return member.kind === 'data' ? memberId({ kind: 'data', name: namePath(member)[0] }) : memberId(member);
}

/** A method that only hands back `this.$super()` also returns a promise when the method it overrides does. */
function withParentResult(member: Member, fromParent: Member[]): Member {
    if (member.kind !== 'method' || !member.returnsSuper) {
        return member;
    }

    const overridden = fromParent.filter(isKind('method')).find(({ name }) => name === member.name);

    return overridden === undefined
        ? member
        : { ...member, returnsPromise: member.returnsPromise || overridden.returnsPromise };
}

function runtimeMembers(
    unit: ComponentUnit,
    components: ReadonlyMap<string, ComponentUnit>,
    seen: ReadonlySet<string>,
): Member[] {
    const parent = unit.extends === null || seen.has(unit.extends) ? undefined : components.get(unit.extends);

    if (parent === undefined) {
        return unit.members;
    }

    const fromParent = runtimeMembers(parent, components, new Set([...seen, parent.name])).filter(
        (member) => !MEMBER_KINDS[member.kind].inheritedWhenRead,
    );
    const own = unit.members.map((member) => withParentResult(member, fromParent));
    const overridden = new Set(own.map(overrideId));

    return [...own, ...fromParent.filter((member) => !overridden.has(overrideId(member)))];
}

/**
 * @private
 *
 * The component with the members it has at runtime. The options object of an extend child declares only what
 * the child overrides, the rest it inherits along its extend chain. The kinds that are `inheritedWhenRead` come
 * with what the child inherits already.
 */
export function withInheritedMembers(unit: ComponentUnit, components: ReadonlyMap<string, ComponentUnit>): ComponentUnit {
    return { ...unit, members: runtimeMembers(unit, components, new Set([unit.name])) };
}
