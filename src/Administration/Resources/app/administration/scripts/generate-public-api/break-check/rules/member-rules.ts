/**
 * @sw-package framework
 *
 * The rules of the break check for the members of a unit. A member that is gone or new is one rule per kind,
 * built from the table of kinds. The rules below them are about what only one kind has, such as the parameters
 * of a method. Each rule says in its texts what a plugin notices of the change, in the words of `plugin-use.ts`
 * where a component and a service differ.
 */
import type { BcChangeKind, Marker } from '../../../../eslint-rules/deprecation-rules/utils/api-markers';
import { SNIPPET_MARKER_FILE } from '../../../public-api-source-files';
import { byCodePoint } from '../../helpers/code-point-order';
import type { FlagContext } from '../../model/flag-states';
import {
    CALLABLE_KINDS,
    enclosingNames,
    goesOnFromHostPath,
    hasSharedNames,
    isKind,
    isSdkKind,
    isTemplateMember,
    KINDS,
    lastHost,
    MEMBER_KINDS,
    memberId,
    namePath,
    parameterId,
    PLURAL_COUNT_PLACEHOLDERS,
    positionKind,
    propType,
    renderingHostPath,
    rendersAtIdentifier,
    routeParameters,
    startsWithHostPath,
} from '../../model/members';
import type { CallableKind, DefaultValue, Member, MemberKind, Parameter, RoleItem } from '../../model/members';
import type { SourceLine } from '../../model/source-line';
import { announcesRemoval } from '../announcements';
import { coveringDeprecation } from '../facts/block-facts';
import type { BlockFacts } from '../facts/block-facts';
import type { UnitFacts } from '../facts/unit-facts';
import { sectionLine } from '../facts/member-facts';
import { sharedNameExample } from '../plugin-use';
import type { PluginUse } from '../plugin-use';
import { rule, worded } from './rule';
import {
    ADDITION_FIX,
    additionText,
    announcesBecomingPrivate,
    bcChangeTag,
    becamePrivateTexts,
    inMajorState,
    isBcChange,
    patternFix,
    removalFix,
    removalTag,
    renameTag,
    scriptComment,
    twigComment,
} from './texts';
import type { BreakTexts, ElementExample, Rule, RuleDefinition, TextContext, Worded } from './rule';

/** The first place of every member of the kind. What a rule compares of all places, it reads from the facts. */
function membersOf<Kind extends MemberKind>(facts: UnitFacts, kind: Kind): Member<Kind>[] {
    return [...facts.members[kind].values()].map(([member]) => member);
}

/** A member that both commits have. */
interface Kept<Kind extends MemberKind = MemberKind> {
    was: Member<Kind>;
    now: Member<Kind>;
}

/** A member the unit had and a plugin still finds: in the unit, or for a name all units share in one that took it over. */
function inBoth<Kind extends MemberKind>(base: UnitFacts, head: UnitFacts, kind: Kind): Kept<Kind>[] {
    return membersOf(base, kind).flatMap((was) => {
        const [now] = head.reachable[kind].get(was.name) ?? [];

        return now === undefined ? [] : [{ was, now }];
    });
}

/** The object a nested data key stands in, `null` for every other member. */
function parentName(member: Pick<Member, 'kind' | 'name'>): string | null {
    const path = namePath(member);

    return path.length > 1 ? path.slice(0, -1).join('.') : null;
}

/** A nested data key goes with its object, when the change is about that object too. */
function withoutNestedKeys<Item>(changed: Item[], memberOf: (item: Item) => { kind: MemberKind; name: string }): Item[] {
    const changedNames = new Set(changed.map((item) => memberOf(item).name));

    return changed.filter((item) => {
        const parent = parentName(memberOf(item));

        return parent === null || !changedNames.has(parent);
    });
}

function onlyIn<Kind extends MemberKind>(facts: UnitFacts, other: UnitFacts, kind: Kind): Member<Kind>[] {
    return withoutNestedKeys(
        membersOf(facts, kind).filter(({ name }) => !other.reachable[kind].has(name)),
        ({ name }) => ({ kind, name }),
    );
}

function ownParameters({ parameters }: Pick<Member, 'kind'> & { parameters?: Parameter[] | null }): Parameter[] | null {
    return parameters ?? null;
}

/** How plugin code uses the member, a method with the parameters that the source names for it. */
function usageOf<Kind extends MemberKind>(
    member: Member<Kind>,
    parameters: Parameter[] | null = ownParameters(member),
): ElementExample {
    const named = parameters?.map((parameter) => `${parameter.rest ? '...' : ''}${parameterId(parameter)}`) ?? null;

    return (use) => sharedNameExample({ member, parameters: named }) ?? use.memberExample({ member, parameters: named });
}

function samePlace(a: Member<'position'>, b: Member<'position'>): boolean {
    return a.block === b.block && a.at.file === b.at.file && a.at.line === b.at.line;
}

/**
 * What plugin code uses of a member. An extension uses a position on a host that renders nothing at the identifier
 * through a position that the host renders from it, which the unit has at the same place.
 */
function exampleOf(member: Member, facts: UnitFacts): ElementExample {
    if (!isKind('position')(member) || rendersAtIdentifier(member.host)) {
        return usageOf(member);
    }

    const [rendered] = [...facts.members.position.values()]
        .flat()
        .filter(
            (other) =>
                other.name.startsWith(member.name) &&
                goesOnFromHostPath(other.host, member.host) &&
                rendersAtIdentifier(other.host) &&
                samePlace(member, other),
        )
        .sort((a, b) => byCodePoint(a.name, b.name));

    return usageOf(rendered ?? member);
}

/** The member as the element of a change, or something `below` it such as `/param:item`. */
function memberElement<Kind extends MemberKind>(member: Member<Kind>, below = '') {
    const { name, at, isPrivate } = member;
    const kind: Kind = member.kind;

    return {
        element: `${memberId({ kind, name })}${below}`,
        at,
        isPrivate,
        isPublicInPrivateUnit: hasSharedNames(kind),
        kind,
        name,
        example: usageOf(member),
    };
}

/**
 * The element of a change to a member that both commits have, with its line at each of them. Whether it is
 * private is decided at the base: a member that becomes `@private` with the change was public API until then.
 * Plugins were written against the base too, so their code uses the member as it was there.
 */
function keptElement<Kind extends MemberKind>({ was, now }: Kept<Kind>, below = '') {
    return { ...memberElement(now, below), atBase: was.at, isPrivate: was.isPrivate, example: usageOf(was) };
}

/** The markers in the comment above the member, in all its places. */
function ownMarkers({ kind, name }: Pick<Member, 'kind' | 'name'>, facts: UnitFacts): Marker[] {
    return facts.members[kind].get(name)?.flatMap(({ markers }) => markers) ?? [];
}

/**
 * The markers that announce a change to a member: its own and those of the members it stands in. A change only
 * carries the name, so the member is looked up in the facts, where a route has its ancestors.
 */
function announcingMarkers(member: Pick<Member, 'kind' | 'name'>, facts: UnitFacts): Marker[] {
    const [place = member] = facts.members[member.kind].get(member.name) ?? [];

    return [...enclosingNames(place), member.name].flatMap((name) => ownMarkers({ kind: member.kind, name }, facts));
}

function serialized(marker: Marker): string {
    return JSON.stringify(marker);
}

/** The deprecations of a place in the hosts that render it, see `relayed-positions.ts`. */
function hostDeprecationsOf(place: Member): Marker[] {
    return isKind('position')(place) ? place.hostDeprecations : [];
}

/**
 * A slot or a ref carries no comment of its own. It goes away with a deprecated block around it, when it does so
 * in every place. A position that a host renders also goes away with a deprecated block around it in the host.
 */
function enclosingDeprecations({ kind, name }: Pick<Member, 'kind' | 'name'>, facts: UnitFacts): Marker[] {
    return coveringDeprecation(
        (facts.members[kind].get(name) ?? [])
            .filter(isTemplateMember)
            .map((place) => [
                ...(place.block === null ? [] : (facts.blocks.get(place.block)?.deprecations ?? [])),
                ...hostDeprecationsOf(place),
            ]),
    );
}

function label(kind: MemberKind): string {
    return MEMBER_KINDS[kind].label;
}

/**
 * What a removal policy reads about a removed member besides its name. `renderedBy` are the hosts that stop
 * rendering a position although the unit still renders them as before, see `relayed-positions.ts`.
 */
interface RemovalContext {
    renderedBy?: string[];
}

/** A member that is gone, the new member that probably replaces it, and what its policy reads about it. */
type Removed = RemovalContext & { kind: MemberKind; name: string; rename: string | undefined };

/** What a finding about a removed member says, besides what a plugin notices of it, and what announces it. */
interface RemovalPolicy {
    markers: (member: Pick<Member, 'kind' | 'name'>, facts: UnitFacts) => Marker[];
    /** What the texts need to know of the member, which only the base commit has, and of the head commit. */
    context?: (member: Pick<Member, 'name'>, base: UnitFacts, head: UnitFacts) => RemovalContext;
    /** How the finding says that the member is gone. */
    gone: (removed: Removed) => string;
    /** The comment that the fix adds, as the source of the member writes it. */
    marker: (removed: Removed, flags: FlagContext) => string;
    /** `marker` is that comment. */
    fix: (removed: Removed, marker: string) => string;
    /** What the author of a new member of the kind can do about it being public. */
    additionFix?: string;
}

/** A member of the options object can stay beside its replacement, with a marker that announces its removal. */
const IN_SCRIPT: RemovalPolicy = {
    markers: announcingMarkers,
    gone: ({ kind }) => `The ${label(kind)} is gone`,
    marker: ({ rename }, flags) => scriptComment(rename === undefined ? removalTag(flags) : renameTag(rename, flags)),
    fix: ({ kind, name, rename }, marker) =>
        rename === undefined
            ? removalFix(label(kind), marker)
            : `${patternFix('Rename')} Keep ${name} and mark it ${marker}.`,
    additionFix: ADDITION_FIX,
};

function goneByName({ kind, name }: Removed): string {
    return `The ${label(kind)} ${name} is gone`;
}

/** The line of a finding about a member of the template is that of a block, so the finding names the member. */
const IN_TEMPLATE: RemovalPolicy = {
    markers: enclosingDeprecations,
    gone: goneByName,
    marker: (_removed, flags) => twigComment(removalTag(flags)),
    fix: ({ kind }, marker) =>
        `keep the ${label(kind)}, or remove it with the block around it once that block is marked ${marker}.`,
};

/**
 * A member of a script that has no option of its own kind around it: a call inside a method, or an entry of a
 * module manifest. It can stay, with a marker in the comment above it. The line of a finding about it is that of
 * the whole script or registration, so the finding names the member.
 */
const NAMED_IN_SCRIPT: RemovalPolicy = { ...IN_SCRIPT, gone: goneByName };

/**
 * The hosts that stop rendering a place of a position although the unit still gives them its identifier, or still
 * renders them without one. A unit that takes the identifier away or gives it to another host removes the position
 * itself.
 */
function renderersOf(position: string, base: UnitFacts, head: UnitFacts): string[] {
    const headPlaces = [...head.members.position.values()].flat();
    const stillGiven = (identifier: string | null, hostPath: string) =>
        headPlaces.some((place) => place.identifier === identifier && startsWithHostPath(place.host, hostPath));
    const renderers = (base.members.position.get(position) ?? []).flatMap(({ identifier, host }) => {
        const hostPath = renderingHostPath(host);

        return hostPath !== undefined && stillGiven(identifier, hostPath) ? [lastHost(hostPath)] : [];
    });

    return [...new Set(renderers)].sort(byCodePoint);
}

/**
 * A position that a host renders goes away in the template of that host. Every unit that puts an identifier on the
 * host reports it, so the finding names the host, where the change and its marker belong. A position that the unit
 * removes itself is worded as any member of the template.
 */
const IN_HOST_TEMPLATE: RemovalPolicy = {
    ...IN_TEMPLATE,
    context: ({ name }, base, head) => ({ renderedBy: renderersOf(name, base, head) }),
    gone: (removed) => {
        const { kind, name, renderedBy = [] } = removed;

        return renderedBy.length === 0
            ? goneByName(removed)
            : `The ${label(kind)} ${name} that ${renderedBy.join(' or ')} renders is gone`;
    },
    fix: (removed, marker) => {
        const { kind, renderedBy = [] } = removed;

        return renderedBy.length === 0
            ? IN_TEMPLATE.fix(removed, marker)
            : `keep the ${label(kind)} in ${renderedBy.join(' and ')}, or remove it with the block around it there once that block is marked ${marker}.`;
    },
};

const MARKER_FILE = `${SNIPPET_MARKER_FILE} in its snippet folder`;

/**
 * A snippet key has no comment, so `deprecated.json` beside its English snippets holds its marker. A plugin
 * cannot hide a key either, so its addition has no fix.
 */
const IN_SNIPPET_FOLDER: RemovalPolicy = {
    markers: announcingMarkers,
    gone: goneByName,
    marker: ({ name, rename }, flags) =>
        `"${name}": "${rename === undefined ? removalTag(flags) : renameTag(rename, flags)}"`,
    fix: ({ name, rename }, marker) =>
        rename === undefined
            ? `${patternFix('Removal')} Keep the snippet key and add ${marker} to ${MARKER_FILE}.`
            : `${patternFix('Rename')} Keep ${name} and add ${marker} to ${MARKER_FILE}.`,
};

/**
 * How the break check treats a member that comes or goes, per kind. `effect` is what a plugin notices when the
 * member is gone. A new ref is no API a plugin can be told to rely on, so it is no addition.
 */
const COMING_AND_GOING: Record<
    MemberKind,
    { effect: (name: string, use: PluginUse) => string; removal: RemovalPolicy; isAddition: boolean }
> = {
    mixin: {
        effect: (name) => `plugin overrides that use a member of ${name} through this fail`,
        removal: IN_SCRIPT,
        isAddition: true,
    },
    inject: {
        effect: (name) => `plugin overrides that read this.${name} get undefined`,
        removal: IN_SCRIPT,
        isAddition: true,
    },
    provide: {
        effect: (name) => `plugin components that inject ${name} get undefined`,
        removal: IN_SCRIPT,
        isAddition: true,
    },
    prop: {
        effect: (name) =>
            `a value that plugin templates pass as ${name} falls through as an HTML attribute, and plugin overrides that read this.${name} get undefined`,
        removal: IN_SCRIPT,
        isAddition: true,
    },
    emit: {
        effect: (name) => `listeners that plugin templates add with @${name} are no longer called by the component`,
        removal: IN_SCRIPT,
        isAddition: true,
    },
    slot: {
        effect: (name) => `content that plugin templates pass to the slot ${name} is no longer rendered`,
        removal: IN_TEMPLATE,
        isAddition: true,
    },
    data: {
        effect: (name) => `plugin overrides that read or set this.${name} work on a value the component ignores`,
        removal: IN_SCRIPT,
        isAddition: true,
    },
    computed: {
        effect: (name) => `plugin overrides that call $super('${name}') throw at runtime`,
        removal: IN_SCRIPT,
        isAddition: true,
    },
    state: {
        effect: (name, use) => use.withoutProperty(name),
        removal: IN_SCRIPT,
        isAddition: true,
    },
    getter: {
        effect: (name, use) => use.withoutProperty(name),
        removal: IN_SCRIPT,
        isAddition: true,
    },
    property: {
        effect: (name, use) => use.withoutProperty(name),
        removal: IN_SCRIPT,
        isAddition: true,
    },
    method: {
        effect: (name, use) => use.withoutMethod(name),
        removal: IN_SCRIPT,
        isAddition: true,
    },
    action: {
        effect: (name, use) => use.withoutMethod(name),
        removal: IN_SCRIPT,
        isAddition: true,
    },
    route: {
        effect: (name) => `plugin code that opens ${name}, links to it or names it as a parentPath finds no route`,
        removal: NAMED_IN_SCRIPT,
        isAddition: true,
    },
    navigation: {
        effect: (name) => `plugin navigation entries with the parent ${name} lose their place in the main menu`,
        removal: NAMED_IN_SCRIPT,
        isAddition: true,
    },
    snippet: {
        effect: (name) => `plugin code that translates ${name} shows the key instead of a text`,
        removal: IN_SNIPPET_FOLDER,
        isAddition: true,
    },
    position: {
        effect: (name) => `what extensions add at ${name} through the Extension SDK is no longer rendered`,
        removal: IN_HOST_TEMPLATE,
        isAddition: true,
    },
    dataset: {
        effect: (name) => `extensions that get, subscribe to or update ${name} through the Extension SDK receive no data`,
        removal: NAMED_IN_SCRIPT,
        isAddition: true,
    },
    filter: {
        effect: (name, use) => use.withoutMethod(name),
        removal: NAMED_IN_SCRIPT,
        isAddition: true,
    },
    directive: {
        effect: (name) => `Vue no longer resolves v-${name} in plugin templates, and the directive does nothing there`,
        removal: NAMED_IN_SCRIPT,
        isAddition: true,
    },
    privilege: {
        effect: (name) =>
            `plugin roles that name ${name} as a dependency no longer get its privileges, and the role editor no longer offers it`,
        removal: NAMED_IN_SCRIPT,
        isAddition: true,
    },
    ref: {
        effect: (name) => `plugin overrides that read this.$refs.${name} get undefined`,
        removal: IN_TEMPLATE,
        isAddition: false,
    },
};

/** Everything of a member besides its name and where it stands. The identifier of a position follows its name. */
function shapeOf(member: Member): string {
    return JSON.stringify({ ...member, name: null, identifier: null, at: null, markers: null, states: null });
}

/** A new member of the same kind that looks the same is probably the removed one under a new name. */
function possibleRename(removed: Member, base: UnitFacts, head: UnitFacts): string | undefined {
    const candidates = onlyIn(head, base, removed.kind).filter((added) => shapeOf(added) === shapeOf(removed));

    return candidates.length === 1 ? candidates[0].name : undefined;
}

/** The block, or the closest block around it at the base, that the head still has. */
function remainingBlock(block: string | null, base: UnitFacts, head: UnitFacts): BlockFacts | undefined {
    if (block === null) {
        return undefined;
    }

    const [parent = null] = base.blocks.get(block)?.parents ?? [];

    return head.blocks.get(block) ?? remainingBlock(parent, base, head);
}

/**
 * The line a finding about a removed member points to. The member has no line at the head, so it is the option
 * that held it, or for a member of the template the block around it.
 */
function lineOfRemoved(removed: Member, base: UnitFacts, head: UnitFacts): SourceLine | undefined {
    return isTemplateMember(removed) ? remainingBlock(removed.block, base, head)?.at : sectionLine(removed, head);
}

function memberMissing(kind: MemberKind): Rule {
    const { effect, removal } = COMING_AND_GOING[kind];

    return rule({
        id: `${kind}_missing`,
        group: 'Break',
        acrossUnits: hasSharedNames(kind),
        changes: (base, head) =>
            onlyIn(base, head, kind).map((removed) => ({
                ...memberElement(removed),
                example: exampleOf(removed, base),
                at: lineOfRemoved(removed, base, head),
                atBase: removed.at,
                isGone: true as const,
                rename: possibleRename(removed, base, head),
                context: removal.context?.(removed, base, head) ?? {},
            })),
        texts: ({ name, rename, context }, { flags, states, use }) => {
            const removed = { ...context, kind, name, rename };
            const marker = removal.marker(removed, flags);

            return {
                headline: `The ${label(kind)} ${name} is gone${inMajorState(states)}`,
                explanation: `${removal.gone(removed)}${inMajorState(states)}, so ${effect(name, use)}.`,
                fix: removal.fix(removed, marker),
                marker,
                ...(rename === undefined ? {} : { possibleRename: rename }),
            };
        },
        announcement: {
            rule: 'deprecated_removal',
            subject: `The ${label(kind)}`,
            // A lambda, so the type of the change is inferred from `changes` alone.
            markers: (change, facts) => removal.markers(change, facts),
            matches: (_change, marker) => announcesRemoval(marker),
        },
    });
}

function memberAdded(kind: MemberKind): Rule {
    const { additionFix } = COMING_AND_GOING[kind].removal;

    return rule({
        id: `${kind}_added`,
        group: 'Addition',
        acrossUnits: hasSharedNames(kind),
        changes: (base, head) => onlyIn(head, base, kind).map((added) => memberElement(added)),
        texts: () => ({
            explanation: additionText(label(kind)),
            ...(additionFix === undefined ? {} : { fix: additionFix }),
        }),
    });
}

function memberBecamePrivate(kind: MemberKind): Rule {
    return rule({
        id: 'visibility_became_private',
        group: 'Break',
        changes: (base, head) =>
            withoutNestedKeys(
                inBoth(base, head, kind).filter(({ was, now }) => !was.isPrivate && now.isPrivate),
                ({ now }) => now,
            ).map((member) => keptElement(member)),
        texts: ({ name }, { flags }) => becamePrivateTexts(label(kind), { name, used: name }, flags),
        announcement: {
            rule: 'announced_change',
            subject: `The ${label(kind)}`,
            markers: (change, facts) => announcingMarkers(change, facts),
            matches: (_change, marker) => announcesBecomingPrivate(marker),
        },
    });
}

const componentAlone: ElementExample = (use) => use.unitExample;

const propNowRequired = rule({
    id: 'prop_now_required',
    group: 'Break',
    changes: (base, head) =>
        inBoth(base, head, 'prop')
            .filter(({ was, now }) => !was.required && now.required)
            // What breaks is a template that renders the component without the prop.
            .map((prop) => ({ ...keptElement(prop), example: componentAlone })),
    texts: ({ name }, { unit: component, flags }) => {
        const tag = bcChangeTag('PropBecomesRequired', flags);

        return {
            headline: `The prop ${name} is now required`,
            explanation: `The prop is now required, so plugin templates that render ${component} without ${name} fail prop validation.`,
            fix: `${patternFix('Prop becomes required')} Keep ${name} optional, call triggerDeprecationOrThrow when it is missing, and mark it ${tag}.`,
            marker: scriptComment(tag),
        };
    },
    announcement: {
        rule: 'announced_change',
        subject: 'The prop',
        markers: (change, facts) => announcingMarkers(change, facts),
        matches: (_change, marker) => isBcChange(marker, 'PropBecomesRequired'),
    },
});

/** A prop that gets a `PropType` on the constructors it had. Vue checks a value against them as before. */
function isAnnotated({ was, now }: Kept): boolean {
    return (
        was.kind === 'prop' &&
        now.kind === 'prop' &&
        was.constructors === now.constructors &&
        was.annotation === null &&
        now.annotation !== null
    );
}

/** How the declared type of a member changed. Only `retyped` can mean that a plugin gets another kind of value. */
type Transition = 'retyped' | 'gained' | 'lost' | 'annotated';

function transitionOf(member: Kept, from: string | null, to: string | null): Transition {
    if (isAnnotated(member)) {
        return 'annotated';
    }

    if (from === null) {
        return 'gained';
    }

    return to === null ? 'lost' : 'retyped';
}

/** A default that callers no longer fall back to: gone, or another value. */
interface DefaultChange {
    from: string | null;
    to: string | null;
}

function valueOf(value: DefaultValue): string | null {
    return value.kind === 'value' ? value.text : null;
}

/** A factory has no value to compare, so only its removal counts. */
function defaultChange(was: DefaultValue, now: DefaultValue): DefaultChange | null {
    const removed = was.kind !== 'none' && now.kind === 'none';
    const changed = was.kind === 'value' && now.kind === 'value' && was.text !== now.text;

    return removed || changed ? { from: valueOf(was), to: valueOf(now) } : null;
}

/** The default as a marker names it: without spaces, and `undefined` for a default that is gone. */
function markerDefault(value: string | null): string {
    return markerType(value ?? 'undefined');
}

function markerKeysText(keys: Record<string, string>): string {
    return Object.entries(keys)
        .map(([key, value]) => `${key}:${value}`)
        .join(' ');
}

/**
 * The rule for a changed default. `subject` names what holds the default, `named` does so with its name where
 * `subject` has none, `callers` is who falls back to the default, and `marker` the `@bc-change` on the member
 * that announces the new default.
 */
function defaultChanged<Change extends DefaultChange & Pick<Member, 'kind' | 'name'>>({
    id,
    changes,
    subject,
    named = subject,
    callers,
    marker,
}: {
    id: string;
    changes: RuleDefinition<Change>['changes'];
    subject: (change: Change) => string;
    named?: (change: Change) => string;
    callers: (change: Change, context: TextContext) => string;
    marker: { kind: BcChangeKind; holder: Worded<Change>; keys: (change: Change) => Record<string, string> };
}): Rule {
    const markerKeys = (change: Change) => ({ ...marker.keys(change), default: markerDefault(change.to) });

    return rule({
        id,
        group: 'Break',
        changes,
        texts: (change, context) => {
            const tag = bcChangeTag(marker.kind, context.flags, markerKeysText(markerKeys(change)));

            return {
                headline:
                    change.to === null
                        ? `The ${named(change)} no longer has a default`
                        : `The default of the ${named(change)} changed`,
                explanation:
                    change.to === null
                        ? `The ${subject(change)} no longer has a default, so ${callers(change, context)} leave it undefined.`
                        : `The default of the ${subject(change)} changed from ${change.from} to ${change.to}, so ${callers(change, context)} get another value.`,
                fix: `keep the default, or mark the ${worded(marker.holder, change)} ${tag}.`,
                marker: scriptComment(tag),
            };
        },
        announcement: {
            rule: 'announced_change',
            subject: (change) => `The ${worded(marker.holder, change)}`,
            markers: (change, facts) => announcingMarkers(change, facts),
            matches: (change, found) => isBcChange(found, marker.kind, markerKeys(change)),
        },
    });
}

/** A prop that became required needs no default, which `prop_now_required` reports. */
const propDefaultChanged = defaultChanged({
    id: 'prop_default_changed',
    changes: (base, head) =>
        inBoth(base, head, 'prop').flatMap((prop) => {
            const change = prop.now.required ? null : defaultChange(prop.was.default, prop.now.default);

            // The default only reaches a template that renders the component without the prop.
            return change === null ? [] : [{ ...keptElement(prop), ...change, example: componentAlone }];
        }),
    subject: () => 'prop',
    named: ({ name }) => `prop ${name}`,
    callers: ({ name }, { unit: component }) => `plugin templates that render ${component} without ${name}`,
    marker: { kind: 'PropDefaultValueChange', holder: 'prop', keys: () => ({}) },
});

function declaredTypes<Kind extends MemberKind>(members: Kept<Kind>[], typeOf: (member: Member<Kind>) => string | null) {
    return members.flatMap((member) => {
        const from = typeOf(member.was);
        const to = typeOf(member.now);

        return from === to ? [] : [{ ...keptElement(member), from, to, transition: transitionOf(member, from, to) }];
    });
}

/** The kinds that declare a type: those whose details hold a `type` or a `returns`, and a prop, which holds its type in two places. */
type TypedKind =
    | {
          [Kind in MemberKind]: Member<Kind> extends { type: string | null } | { returns: string | null } ? Kind : never;
      }[MemberKind]
    | 'prop';

/** What a plugin holds of a member whose type is no return type: the value it reads or sets. */
function heldValue(name: string): string {
    return `plugin code that reads or sets ${name} may no longer fit`;
}

/**
 * Where each typed kind holds its type, and what another type means: `returned` for a kind whose type is what
 * it returns, which `return_type_changed` reports, and otherwise who holds a value of the old type, for
 * `type_changed`. A kind that is missing here does not compile.
 */
const TYPED: {
    [Kind in TypedKind]: {
        typeOf: (member: Member<Kind>) => string | null;
        retyped: 'returned' | ((name: string) => string);
    };
} = {
    prop: { typeOf: propType, retyped: (name) => `values that plugin templates pass as ${name} may no longer fit` },
    computed: { typeOf: ({ type }) => type, retyped: 'returned' },
    state: { typeOf: ({ type }) => type, retyped: heldValue },
    getter: { typeOf: ({ type }) => type, retyped: 'returned' },
    property: { typeOf: ({ type }) => type, retyped: heldValue },
    method: { typeOf: ({ returns }) => returns, retyped: 'returned' },
    action: { typeOf: ({ returns }) => returns, retyped: 'returned' },
    filter: { typeOf: ({ returns }) => returns, retyped: 'returned' },
};

const TYPED_KINDS = Object.keys(TYPED) as TypedKind[];

function typeChanges<Kind extends TypedKind>(base: UnitFacts, head: UnitFacts, kind: Kind) {
    return declaredTypes(inBoth(base, head, kind), TYPED[kind].typeOf as (member: Member<Kind>) => string | null);
}

function isRetyped({ transition }: { transition: Transition }): boolean {
    return transition === 'retyped';
}

/** How a marker writes a type: a value of a marker ends at a space. */
function markerType(type: string | null): string {
    return (type ?? '').replace(/\s+/g, '');
}

/*
 * Whether another type still fits what plugins pass or read needs the type checker. The rules compare the text
 * of the declaration, so every other text is a break until a reviewer has checked it.
 */
function typeChanged(kind: TypedKind, holder: (name: string) => string): Rule {
    return rule({
        id: 'type_changed',
        group: 'Break',
        changes: (base, head) => typeChanges(base, head, kind).filter(isRetyped),
        texts: ({ name, from, to }) => ({
            headline: `The type of the ${label(kind)} ${name} changed`,
            explanation: `The declared type of the ${label(kind)} changed from ${from} to ${to}, so ${holder(name)}.`,
            fix: `${patternFix('Rename')} Keep ${name} with the type ${from} and add a ${label(kind)} with the new type under a new name.`,
        }),
    });
}

const RETURN_TYPE_MARKERS: readonly BcChangeKind[] = ['ReturnTypeNarrowing', 'ReturnTypeWidening'];

function returnTypeChanged(kind: TypedKind): Rule {
    return rule({
        id: 'return_type_changed',
        group: 'Break',
        changes: (base, head) => typeChanges(base, head, kind).filter(isRetyped),
        texts: ({ name, from, to }, { flags }) => ({
            headline: `The return type of the ${label(kind)} ${name} changed`,
            explanation: `The declared return type of the ${label(kind)} changed from ${from} to ${to}, so plugin code that uses the value of ${name} may no longer fit.`,
            fix: `keep the return type, or mark the ${label(kind)} @bc-change ReturnTypeNarrowing or ReturnTypeWidening version:${flags.majorVersion} type:${markerType(to)}.`,
        }),
        announcement: {
            rule: 'announced_change',
            subject: `The ${label(kind)}`,
            markers: (change, facts) => announcingMarkers(change, facts),
            matches: ({ to }, marker) =>
                RETURN_TYPE_MARKERS.some((markerKind) => isBcChange(marker, markerKind, { type: markerType(to) })),
        },
    });
}

function retyped(kind: TypedKind): Rule {
    const holder = TYPED[kind].retyped;

    return holder === 'returned' ? returnTypeChanged(kind) : typeChanged(kind, holder);
}

const WIDENED_TEXT: Record<
    Exclude<Transition, 'retyped'>,
    (subject: string, from: string | null, to: string | null) => string
> = {
    annotated: (subject, from, to) =>
        `The ${subject} now declares the type ${to}. Vue still checks a value against ${from}, as before.`,
    gained: (subject, _from, to) => `The ${subject} now declares the type ${to}. It was untyped before.`,
    lost: (subject, from) => `The ${subject} no longer declares a type. It was ${from} before.`,
};

const typeWidened = rule({
    id: 'type_widened',
    group: 'Info',
    changes: (base, head) =>
        TYPED_KINDS.flatMap((kind) => typeChanges(base, head, kind)).flatMap((change) =>
            change.transition === 'retyped' ? [] : [{ ...change, transition: change.transition }],
        ),
    texts: ({ kind, from, to, transition }) => ({ explanation: WIDENED_TEXT[transition](label(kind), from, to) }),
});

/** A parameter in both commits: under the same name, or under another name at the same position. */
interface Placed {
    was: Parameter;
    now: Parameter;
}

/**
 * How the parameters of a method changed. They are matched by `parameterId`, because a plugin passes its
 * values by position: a parameter that holds another position at the head receives what the plugin meant for
 * another one.
 *
 * - `removed`: gone, with the kept parameters behind it that move up because of it.
 * - `appended`: new behind every parameter both commits have.
 * - `inserted`: new in front of a parameter both commits have, which then receives the value meant for it.
 * - `renamed`: at the same position under another name, so calls still pass the same value.
 * - `reordered`: the kept parameters stand in another order.
 */
interface ParameterChanges {
    method: Kept<CallableKind>;
    removed: { parameter: Parameter; moved: string[] }[];
    appended: Parameter[];
    inserted: { parameter: Parameter; before: string }[];
    renamed: Placed[];
    placed: Placed[];
    reordered: boolean;
    before: Parameter[];
    after: Parameter[];
}

function names(parameters: Parameter[]): string[] {
    return parameters.map(parameterId);
}

function compareParameters(method: Kept<CallableKind>, before: Parameter[], after: Parameter[]): ParameterChanges {
    const find = (parameters: Parameter[], parameter: Parameter) =>
        parameters.find((candidate) => parameterId(candidate) === parameterId(parameter));
    const kept = before.flatMap((was) => {
        const now = find(after, was);

        return now === undefined ? [] : [{ was, now }];
    });
    const renamed = before.flatMap((was, position): Placed[] => {
        const now = after.at(position);
        const isRename = now !== undefined && !find(after, was) && !find(before, now);

        return isRename ? [{ was, now }] : [];
    });
    const placed = [...kept, ...renamed];
    const isPlaced = (parameter: Parameter) => placed.some(({ now }) => now === parameter);
    const added = after.filter((parameter) => !find(before, parameter) && !isPlaced(parameter));
    const followerOf = (parameter: Parameter) => after.slice(after.indexOf(parameter) + 1).find(isPlaced);
    const keptOrder = (parameters: Parameter[]) =>
        names(parameters.filter((parameter) => find(before, parameter) && find(after, parameter)));

    return {
        method,
        removed: before
            .filter((was) => !find(after, was) && !renamed.some((rename) => rename.was === was))
            .map((parameter) => ({
                parameter,
                moved: kept
                    .filter(
                        ({ was, now }) =>
                            before.indexOf(was) > before.indexOf(parameter) && after.indexOf(now) < before.indexOf(was),
                    )
                    .map(({ now }) => parameterId(now)),
            })),
        appended: added.filter((parameter) => followerOf(parameter) === undefined),
        inserted: added.flatMap((parameter) => {
            const follower = followerOf(parameter);

            return follower === undefined ? [] : [{ parameter, before: parameterId(follower) }];
        }),
        renamed,
        placed,
        reordered: keptOrder(before).join() !== keptOrder(after).join(),
        before,
        after,
    };
}

/** The methods and actions that both commits declare. */
function callablesInBoth(base: UnitFacts, head: UnitFacts): Kept<CallableKind>[] {
    return CALLABLE_KINDS.flatMap((kind): Kept<CallableKind>[] => inBoth(base, head, kind));
}

/** Those of them with parameters the source names. */
function parameterChanges(base: UnitFacts, head: UnitFacts): ParameterChanges[] {
    return callablesInBoth(base, head).flatMap((method) =>
        method.was.parameters === null || method.now.parameters === null
            ? []
            : [compareParameters(method, method.was.parameters, method.now.parameters)],
    );
}

function isRequired({ optional, rest }: Parameter): boolean {
    return !optional && !rest;
}

function parameterElement(method: Kept<CallableKind>, parameter: Parameter) {
    const id = parameterId(parameter);

    return { ...keptElement(method, `/param:${id}`), parameter: id };
}

/** A call that passes what stands in front of `parameter` at the base commit and leaves the parameter out. */
function callWithout({ was }: Kept<CallableKind>, parameter: Parameter): ElementExample {
    const parameters = was.parameters ?? [];

    return usageOf(was, parameters.slice(0, parameters.indexOf(parameter)));
}

/** A change to how a method is called or what it returns, which every call notices. */
type SignatureChange =
    | { change: 'promise'; nowReturnsPromise: boolean }
    | { change: 'order'; before: string; after: string }
    | { change: 'inserted'; parameter: string; before: string };

function signatureTexts(change: SignatureChange, kind: CallableKind, name: string, use: PluginUse): BreakTexts {
    const callable = label(kind);

    switch (change.change) {
        case 'promise':
            return change.nowReturnsPromise
                ? {
                      headline: `The ${callable} ${name} now returns a Promise`,
                      explanation: `The ${callable} now returns a Promise, so ${use.gettingPromise(name)}.`,
                      fix: `keep the ${callable} sync and add an async ${callable} under a new name.`,
                  }
                : {
                      headline: `The ${callable} ${name} no longer returns a Promise`,
                      explanation: `The ${callable} no longer returns a Promise, so ${use.losingPromise(name)}.`,
                      fix: `keep returning a Promise and add a sync ${callable} under a new name.`,
                  };
        case 'order':
            return {
                headline: `The parameters of the ${callable} ${name} changed their order`,
                explanation: `The parameters of the ${callable} changed their order from (${change.before}) to (${change.after}), so ${use.calls(name)} pass their values in the wrong place.`,
                fix: `keep the order of the parameters and add a ${callable} under a new name.`,
            };
        case 'inserted':
            return {
                headline: `The new parameter ${change.parameter} stands in front of ${change.before}`,
                explanation: `The new parameter ${change.parameter} stands in front of ${change.before}, so ${use.calls(name)} pass the value meant for ${change.before} as ${change.parameter}.`,
                fix: `add ${change.parameter} behind the existing parameters.`,
            };
        default:
            return change satisfies never;
    }
}

function withSignature<Element>(element: Element, signature: SignatureChange) {
    return { ...element, signature };
}

const methodSignatureChanged = rule({
    id: 'method_signature_changed',
    group: 'Break',
    changes: (base, head) => [
        ...callablesInBoth(base, head).flatMap((method) => {
            const { was, now } = method;
            // Two declared return types are compared by `return_type_changed`, which a marker can announce.
            const isDeclaredTwice = was.returns !== null && now.returns !== null;

            return isDeclaredTwice ||
                was.returnsPromise === null ||
                now.returnsPromise === null ||
                was.returnsPromise === now.returnsPromise
                ? []
                : [withSignature(keptElement(method), { change: 'promise', nowReturnsPromise: now.returnsPromise })];
        }),
        ...parameterChanges(base, head).flatMap(({ method, reordered, before, after, inserted }) => [
            ...(reordered
                ? [
                      withSignature(keptElement(method), {
                          change: 'order',
                          before: names(before).join(', '),
                          after: names(after).join(', '),
                      }),
                  ]
                : []),
            ...inserted.map(({ parameter, before: follower }) =>
                withSignature(parameterElement(method, parameter), {
                    change: 'inserted',
                    parameter: parameterId(parameter),
                    before: follower,
                }),
            ),
        ]),
    ],
    texts: ({ kind, name, signature }, { use }) => signatureTexts(signature, kind, name, use),
});

const paramMissing = rule({
    id: 'param_missing',
    group: 'Break',
    changes: (base, head) =>
        parameterChanges(base, head).flatMap(({ method, removed }) =>
            removed.map(({ parameter, moved }) => ({ ...parameterElement(method, parameter), moved })),
        ),
    texts: ({ kind, name, parameter, moved }, { flags, use }) => {
        const tag = bcChangeTag('ParameterRemoval', flags, `parameter:${parameter}`);

        return {
            headline: `The parameter ${parameter} is gone`,
            explanation:
                moved.length === 0
                    ? `The parameter ${parameter} is gone, so ${use.withoutParameter(name)}.`
                    : `The parameter ${parameter} is gone and ${moved.join(', ')} moved up, so ${use.calls(name)} pass their values in the wrong place.`,
            fix: `${patternFix('Parameter removal')} Keep ${parameter}, mark the ${label(kind)} ${tag}, and remove it in the major.`,
            marker: scriptComment(tag),
        };
    },
    announcement: {
        rule: 'announced_change',
        subject: ({ kind }) => `The ${label(kind)}`,
        markers: (change, facts) => announcingMarkers(change, facts),
        matches: ({ parameter }, marker) => isBcChange(marker, 'ParameterRemoval', { parameter }),
    },
});

const paramNowRequired = rule({
    id: 'param_now_required',
    group: 'Break',
    changes: (base, head) =>
        parameterChanges(base, head).flatMap(({ method, appended, placed }) => [
            ...appended.filter(isRequired).map((added) => ({ ...parameterElement(method, added), isNew: true })),
            ...placed
                .filter(({ was, now }) => !isRequired(was) && isRequired(now))
                .map(({ was, now }) => ({
                    ...parameterElement(method, now),
                    isNew: false,
                    example: callWithout(method, was),
                })),
        ]),
    texts: ({ kind, name, parameter, isNew }, { flags, use }) => {
        const tag = bcChangeTag('NewRequiredParameter', flags, `parameter:${parameter}`);

        return {
            headline: isNew ? `The new parameter ${parameter} is required` : `The parameter ${parameter} is now required`,
            explanation: isNew
                ? `The ${label(kind)} has a new required parameter ${parameter}, so ${use.calls(name)} that pass the old arguments leave it undefined.`
                : `The parameter ${parameter} lost its default, so ${use.calls(name)} that do not pass it leave it undefined.`,
            fix: `${patternFix('New required parameter')} Keep ${parameter} optional, call triggerDeprecationOrThrow when it is missing, and mark the ${label(kind)} ${tag}.`,
            marker: scriptComment(tag),
        };
    },
    announcement: {
        rule: 'announced_change',
        subject: ({ kind }) => `The ${label(kind)}`,
        markers: (change, facts) => announcingMarkers(change, facts),
        matches: ({ parameter }, marker) => isBcChange(marker, 'NewRequiredParameter', { parameter }),
    },
});

/** A parameter that became required needs no default, which `param_now_required` reports. */
const paramDefaultChanged = defaultChanged({
    id: 'param_default_changed',
    changes: (base, head) =>
        parameterChanges(base, head).flatMap(({ method, placed }) =>
            placed.flatMap(({ was, now }) => {
                const change = isRequired(now) ? null : defaultChange(was.default, now.default);

                return change === null
                    ? []
                    : [{ ...parameterElement(method, now), ...change, example: callWithout(method, was) }];
            }),
        ),
    subject: ({ parameter }) => `parameter ${parameter}`,
    callers: ({ name }, { use }) => `${use.calls(name)} that do not pass it`,
    marker: {
        kind: 'ParameterDefaultValueChange',
        holder: ({ kind }) => label(kind),
        keys: ({ parameter }) => ({ parameter }),
    },
});

const paramAdded = rule({
    id: 'param_added',
    group: 'Addition',
    changes: (base, head) =>
        parameterChanges(base, head).flatMap(({ method, appended }) =>
            appended.filter((added) => !isRequired(added)).map((added) => parameterElement(method, added)),
        ),
    texts: ({ parameter }, { use }) => ({
        explanation: [`A new optional parameter ${parameter}.`, use.newOptionalParameter].filter(Boolean).join(' '),
    }),
});

const methodParamRenamed = rule({
    id: 'method_param_renamed',
    group: 'Info',
    changes: (base, head) =>
        parameterChanges(base, head).flatMap(({ method, renamed }) =>
            renamed.map(({ was, now }) => ({ ...parameterElement(method, now), was: parameterId(was) })),
        ),
    texts: ({ parameter, was }) => ({
        explanation: `The parameter ${was} is now called ${parameter}. It kept its position, so calls pass the same value.`,
    }),
});

/** What a ref points to in all its places: a tag, and `[]` behind it for a ref inside a `v-for`. */
function refTargets(facts: UnitFacts, name: string): string {
    const targets = (facts.members.ref.get(name) ?? []).map(({ target, list }) => `${target}${list ? '[]' : ''}`);

    return [...new Set(targets)].sort().join(' or ');
}

const refTargetChanged = rule({
    id: 'ref_target_changed',
    group: 'Break',
    changes: (base, head) =>
        inBoth(base, head, 'ref')
            .map((ref) => ({
                ...keptElement(ref),
                from: refTargets(base, ref.was.name),
                to: refTargets(head, ref.now.name),
            }))
            .filter(({ from, to }) => from !== to),
    texts: ({ name, from, to }) => ({
        headline: `The template ref ${name} now points to ${to}`,
        explanation: `The template ref ${name} now points to ${to} instead of ${from}, so plugin code that calls methods on it fails.`,
        fix: `${patternFix('Rename')} Keep the ref ${name} on ${from} and give the ref on ${to} another name.`,
    }),
});

/** The elements that carry a position identifier in `places`. */
function hostsOf(places: Member<'position'>[] = []): string[] {
    return [...new Set(places.map(({ host }) => host))].sort();
}

/**
 * The hosts that render something for an extension, of a kind that none of `others` has. A migration renames a
 * host without changing its kind.
 */
function hostsOfOtherKinds(hosts: string[], others: string[]): string[] {
    const kinds = new Set<string>(others.map(positionKind)).add('attribute');

    return hosts.filter((host) => !kinds.has(positionKind(host)));
}

/**
 * The hosts of `from` that render something at the identifier itself, of a kind that none of `to` has. A card
 * renders only the positions that follow from the identifier, which `position_missing` guards by their own names.
 */
function lostHosts(from: string[], to: string[]): string[] {
    return hostsOfOtherKinds(from, to).filter(rendersAtIdentifier);
}

/**
 * A position identifier that only gains a kind of element still renders what extensions add for the others. A
 * unit answers for the hosts it had itself, which may live on in a unit that took the name over.
 */
const positionKindChanged = rule({
    id: 'position_kind_changed',
    group: 'Break',
    acrossUnits: true,
    changes: (base, head) =>
        inBoth(base, head, 'position')
            .map((position) => {
                const from = hostsOf(base.members.position.get(position.was.name));
                const to = hostsOf(head.reachable.position.get(position.now.name));

                return {
                    ...keptElement(position),
                    example: exampleOf(position.was, base),
                    lost: lostHosts(from, to).join(' or '),
                    added: hostsOfOtherKinds(to, from).join(' or '),
                    to: to.join(' or '),
                };
            })
            .filter(({ lost }) => lost !== ''),
    texts: ({ name, lost, added, to }) => ({
        headline: `The position identifier ${name} no longer sits on ${lost}`,
        explanation: `The position identifier ${name} now sits on ${to} and no longer on ${lost}, so what extensions add there for ${lost} is no longer rendered.`,
        fix: `${patternFix('Rename')} Keep the position identifier ${name} on ${lost}${added === '' ? '' : ` and give ${added} another one`}.`,
    }),
});

type KeptChange<Kind extends MemberKind, Detail> = (was: Member<Kind>, now: Member<Kind>) => Detail | null;

type KeptAnnouncement<Change> = Pick<NonNullable<RuleDefinition<Change>['announcement']>, 'subject' | 'matches'>;

/**
 * A rule about a member of the kind that both commits have, for a name that all units share in whatever unit.
 * `change` reads what the texts need from the member at both commits, `null` when the rule has nothing to say
 * about it. `announcement` says which marker on the member announces the change.
 *
 * The path of a child route builds on the path of its parent, so a change to the parent's path changes the
 * child's too. `beyondParent` keeps what the change of a member adds to the change of the member it stands in,
 * `null` for nothing, so that the finding of the parent covers the members below it.
 */
function keptMemberRule<Kind extends MemberKind, Detail extends object, Group extends 'Break' | 'Info'>(
    kind: Kind,
    {
        change,
        announcement,
        beyondParent = (child) => child,
        ...definition
    }: Pick<RuleDefinition<Detail & { name: string }, Group>, 'id' | 'group' | 'texts'> & {
        change: KeptChange<Kind, Detail>;
        announcement?: KeptAnnouncement<Detail & { name: string }>;
        beyondParent?: (child: Detail, parent: Detail) => Detail | null;
    },
): Rule {
    return rule({
        ...definition,
        acrossUnits: hasSharedNames(kind),
        announcement: announcement && {
            ...announcement,
            rule: 'announced_change',
            markers: ({ name }, facts) => announcingMarkers({ kind, name }, facts),
        },
        changes: (base, head) => {
            const changed = inBoth(base, head, kind).flatMap((member) => {
                const detail = change(member.was, member.now);

                return detail === null ? [] : [{ member, detail }];
            });
            const details = new Map(changed.map(({ member, detail }) => [member.was.name, detail]));

            return changed.flatMap(({ member, detail }) => {
                const parent = details.get(enclosingNames(member.was).at(-1) ?? '');
                const own = parent === undefined ? detail : beyondParent(detail, parent);

                return own === null ? [] : [{ ...keptElement(member), ...own }];
            });
        },
    });
}

function parentOf({ ancestors }: Member<'route'>): string | null {
    return ancestors.at(-1) ?? null;
}

/** The names of `parameters` that `others` does not have. */
function namesMissingFrom(parameters: { name: string }[], others: { name: string }[]): string[] {
    const known = new Set(others.map(({ name }) => name));

    return parameters.map(({ name }) => name).filter((name) => !known.has(name));
}

function requiredIn(path: string): { name: string }[] {
    return routeParameters(path).filter((parameter) => parameter.isRequired);
}

/** A change to the parameters of a path that `changed` names, from the path at both commits. */
interface ParameterChange {
    id: string;
    changed: (was: string, now: string) => string[];
    texts: (change: { name: string; parameters: string; to: string }) => BreakTexts;
}

const PARAMETER_CHANGES: readonly ParameterChange[] = [
    {
        id: 'route_param_missing',
        changed: (was, now) => namesMissingFrom(routeParameters(was), routeParameters(now)),
        texts: ({ name, parameters, to }) => ({
            headline: `The route ${name} lost ${parameters}`,
            explanation: `The path of the route ${name} is now ${to} and no longer has ${parameters}, so plugin code that opens the route with it passes a value that the route ignores.`,
            fix: `keep ${parameters} in the path of the route.`,
        }),
    },
    {
        // A parameter that is new or lost its `?` or `*`, without which the router does not resolve the route.
        id: 'route_param_required',
        changed: (was, now) => namesMissingFrom(requiredIn(now), requiredIn(was)),
        texts: ({ name, parameters, to }) => ({
            headline: `The route ${name} now requires ${parameters}`,
            explanation: `The path of the route ${name} is now ${to} and requires ${parameters}, so plugin code that opens the route without it fails with "Missing required param".`,
            fix: `make ${parameters} optional with a ? after it.`,
        }),
    },
];

/** A Break about the parameters of a path, which a child reports only beyond those of its parent. */
function parameterRule({ id, changed, texts }: ParameterChange): Rule {
    return keptMemberRule('route', {
        id,
        group: 'Break',
        change: (was, now) => {
            const parameters = changed(was.path, now.path);

            return parameters.length === 0 ? null : { parameters, to: now.path };
        },
        beyondParent: (child, parent) => {
            const parameters = child.parameters.filter((parameter) => !parent.parameters.includes(parameter));

            return parameters.length === 0 ? null : { ...child, parameters };
        },
        texts: ({ name, parameters, to }) =>
            texts({
                name,
                parameters: `the ${parameters.length === 1 ? 'parameter' : 'parameters'} ${parameters.join(', ')}`,
                to,
            }),
    });
}

function changesParameters(was: string, now: string): boolean {
    return PARAMETER_CHANGES.some(({ changed }) => changed(was, now).length > 0);
}

/** Only a top-level route passes the `routeMiddleware` of a plugin, and a child renders inside its parent. */
const routeParentChanged = keptMemberRule('route', {
    id: 'route_parent_changed',
    group: 'Break',
    change: (was, now) => {
        const from = parentOf(was);
        const to = parentOf(now);

        return (from === null) === (to === null) ? null : { from, to };
    },
    texts: ({ name, from, to }) =>
        to === null
            ? {
                  headline: `The route ${name} is no longer a child of ${from}`,
                  explanation: `The route ${name} is now a top-level route and no longer a child of ${from}, so it no longer renders inside the page of ${from}.`,
                  fix: `keep the route ${name} below ${from}.`,
              }
            : {
                  headline: `The route ${name} is now a child of ${to}`,
                  explanation: `The route ${name} is now a child of ${to} and no longer a top-level route, so the routeMiddleware of a plugin no longer gets it and cannot add child routes to it.`,
                  fix: `keep the route ${name} at the top level.`,
              },
});

/** A path whose parameters changed is the business of the rules about parameters. */
const routePathChanged = keptMemberRule('route', {
    id: 'route_path_changed',
    group: 'Info',
    change: (was, now) =>
        was.path === now.path || changesParameters(was.path, now.path) ? null : { from: was.path, to: now.path },
    beyondParent: (child, parent) =>
        child.from.startsWith(parent.from) &&
        child.to.startsWith(parent.to) &&
        child.from.slice(parent.from.length) === child.to.slice(parent.to.length)
            ? null
            : child,
    texts: ({ name, from, to }) => ({
        explanation: `The path of the route ${name} changed from ${from} to ${to}, so links and bookmarks with the old path no longer open it.`,
    }),
});

const routeComponentChanged = keptMemberRule('route', {
    id: 'route_component_changed',
    group: 'Info',
    change: (was, now) =>
        was.component === now.component || was.component === null ? null : { from: was.component, to: now.component },
    texts: ({ name, from, to }) => ({
        explanation: `The route ${name} now renders ${to ?? 'no component'} instead of ${from}, so plugin overrides of ${from} no longer apply to this page.`,
    }),
});

/** How a text names the placeholders, and how it refers back to them. */
function placeholderWords(placeholders: string[]): { list: string; them: string } {
    const written = placeholders.map((placeholder) => `{${placeholder}}`).join(', ');

    return placeholders.length === 1
        ? { list: `the placeholder ${written}`, them: 'it' }
        : { list: `the placeholders ${written}`, them: 'them' };
}

/** Callers of a key cannot follow a change to what they pass or get, so the text moves to a new key. */
function newKeyFix(name: string, flags: FlagContext): string {
    return `${patternFix('Rename')} Keep ${name} as it was, add the new text under a new key, and add ${IN_SNIPPET_FOLDER.marker({ kind: 'snippet', name, rename: '<new key>' }, flags)} to ${MARKER_FILE}.`;
}

/**
 * A placeholder of the text at the head that callers have to pass a value for, which they did not before. Callers
 * pass a plural count already when the text had plural forms, which fills `{count}` and `{n}`.
 */
const snippetParamAdded = keptMemberRule('snippet', {
    id: 'snippet_param_added',
    group: 'Break',
    change: (was, now) => {
        const known = new Set([...was.placeholders, ...(was.forms > 1 ? PLURAL_COUNT_PLACEHOLDERS : [])]);
        const added = now.placeholders.filter((placeholder) => !known.has(placeholder));

        return added.length === 0 ? null : { added };
    },
    texts: ({ name, added }, { flags }) => {
        const { list, them } = placeholderWords(added);

        return {
            headline: `The snippet key ${name} has ${list} now`,
            explanation: `The English text of ${name} now has ${list}, so plugin code that translates ${name} passes no value for ${them} and shows the text with a gap.`,
            fix: newKeyFix(name, flags),
        };
    },
});

/** `$t` shows the key of a list instead of a text, and `$tm` returns a text instead of a list. */
const snippetListChanged = keptMemberRule('snippet', {
    id: 'snippet_list_changed',
    group: 'Break',
    change: (was, now) => (was.list === now.list ? null : { list: now.list }),
    texts: ({ name, list }, { flags }) => ({
        headline: `The snippet key ${name} is ${list ? 'a list of texts' : 'a single text'} now`,
        explanation: list
            ? `The English text of ${name} is a list of texts now, so plugin code that translates ${name} with $t shows the key instead of a text.`
            : `The English list of ${name} is a single text now, so plugin code that reads ${name} with $tm gets a text instead of a list.`,
        fix: newKeyFix(name, flags),
    }),
});

/** Callers pass a value that the text ignores, which only matters to plugin texts that override the key. */
const snippetParamMissing = keptMemberRule('snippet', {
    id: 'snippet_param_missing',
    group: 'Info',
    change: (was, now) => {
        const lost = was.placeholders.filter((placeholder) => !now.placeholders.includes(placeholder));

        return lost.length === 0 ? null : { lost };
    },
    texts: ({ name, lost }) => {
        const { list, them } = placeholderWords(lost);

        return {
            explanation: `The English text of ${name} no longer has ${list}, so plugin texts that override ${name} and use ${them} show nothing for ${them}.`,
        };
    },
});

/** `2 plural forms instead of 3`, or `no plural forms instead of 2`. */
function formsChangeText(from: number, to: number): string {
    return `${to === 1 ? 'no plural forms' : `${to} plural forms`} instead of ${from === 1 ? 'none' : from}`;
}

/**
 * vue-i18n picks a form by the plural count whatever their number is. Callers of a text that had no plural forms
 * pass no count, so they get its first form.
 */
const snippetPluralFormsChanged = keptMemberRule('snippet', {
    id: 'snippet_plural_forms_changed',
    group: 'Info',
    change: (was, now) => (was.forms === now.forms ? null : { from: was.forms, to: now.forms }),
    texts: ({ name, from, to }) => ({
        explanation:
            `The English text of ${name} now has ${formsChangeText(from, to)}, ` +
            (from === 1
                ? `so plugin code that translates ${name} without a plural count shows its first form`
                : 'so a count can select another form than before') +
            `, and plugin texts that override ${name} no longer have the same forms.`,
    }),
});

function parentText(parent: string | null): string {
    return parent === null ? 'no parent' : `the parent ${parent}`;
}

/** The role editor groups the privileges by their parent. */
const privilegeParentChanged = keptMemberRule('privilege', {
    id: 'privilege_parent_changed',
    group: 'Info',
    change: (was, now) => (was.parent === now.parent ? null : { from: was.parent, to: now.parent }),
    texts: ({ name, from, to }) => ({
        explanation: `The privilege ${name} now has ${parentText(to)} instead of ${parentText(from)}, so the role editor lists it under another parent.`,
    }),
});

/**
 * The privileges service merges an entry of a plugin into the entry of core with the same category and key. An
 * entry with the old category becomes an entry of its own, and the service finds the role of core first. A
 * category the snapshot cannot read is a note of the folder, so it is not compared.
 */
const privilegeCategoryChanged = keptMemberRule('privilege', {
    id: 'privilege_category_changed',
    group: 'Break',
    change: ({ category: from }, { category: to }) => (from === null || to === null || from === to ? null : { from, to }),
    texts: ({ name, from, to }, { flags }) => {
        const tag = bcChangeTag('RegistryGroupChange', flags, `group:${to}`);

        return {
            headline: `The privilege ${name} is in the category ${to} now`,
            explanation: `The privilege ${name} is now in the category ${to} instead of ${from}, so plugin entries with its key and the category ${from} no longer extend it, and the privileges they add to ${name} are not granted.`,
            fix:
                `${patternFix('Category change')} Keep the entry in the category ${from} while ${flags.majorFlag} is off ` +
                `and mark it ${scriptComment(tag)}, and register it in ${to} only with the flag on.`,
            marker: scriptComment(tag),
        };
    },
    announcement: {
        subject: 'The privilege',
        matches: ({ to }, marker) => isBcChange(marker, 'RegistryGroupChange', { group: to }),
    },
});

type RoleList = 'dependencies' | 'privileges';

/** What a role selects or grants, as the texts name it. */
function itemText({ name, grantsOf }: Pick<RoleItem, 'name' | 'grantsOf'>): string {
    return grantsOf === null ? name : `the privileges of ${grantsOf}`;
}

/** The item as the source writes it. */
function itemCode({ name, grantsOf }: Pick<RoleItem, 'name' | 'grantsOf'>): string {
    return grantsOf === null ? name : `Shopware.Service('privileges').getPrivileges('${grantsOf}')`;
}

/** The items of a list in all places of a role at the commit, in source order and once each. */
function roleItems(facts: UnitFacts, role: string, list: RoleList): RoleItem[] | null {
    const places = facts.reachable.privilege.get(role);

    if (places === undefined) {
        return null;
    }

    const items = new Map<string, RoleItem>();

    places
        .flatMap((place) => place[list])
        .forEach((item) =>
            items.set(item.name, { ...item, markers: [...(items.get(item.name)?.markers ?? []), ...item.markers] }),
        );

    return [...items.values()];
}

/** The privileges and the roles that a role resolves to, through its dependencies and `getPrivileges` calls. */
interface Resolved {
    privileges: Set<string>;
    roles: Set<string>;
}

/**
 * What the privileges service resolves a role to at the commit, as `_getPrivilegesWithDependencies` does: it
 * visits every role once, the dependencies before the privileges, and adds the name of a role only when it reaches
 * the role through dependencies alone. A `getPrivileges` call resolves its role without names.
 */
function resolve(facts: UnitFacts, start: string, withRoles: boolean): Resolved {
    const resolved: Resolved = { privileges: new Set(), roles: new Set() };
    const visited = new Set<string>();
    const visit = (role: string, addsRole: boolean): void => {
        const dependencies = roleItems(facts, role, 'dependencies');
        const privileges = roleItems(facts, role, 'privileges');

        if (visited.has(role) || dependencies === null || privileges === null) {
            return;
        }

        visited.add(role);
        dependencies.forEach(({ name }) => visit(name, addsRole));
        privileges.forEach(({ name, grantsOf }) =>
            grantsOf === null ? resolved.privileges.add(name) : visit(grantsOf, false),
        );

        if (addsRole) {
            resolved.roles.add(role);
        }
    };

    visit(start, withRoles);

    return resolved;
}

/**
 * The role editor saves a role with what it resolves to. `stillResolved` says whether the role at the head still
 * resolves to an item it no longer lists. A `getPrivileges` call counts with what its role resolved to at the base.
 */
const ROLE_LISTS: {
    [List in RoleList]: {
        element: string;
        noun: string;
        verb: string;
        lost: (item: string) => string;
        stillResolved: (item: RoleItem, role: Resolved, base: UnitFacts) => boolean;
    };
} = {
    dependencies: {
        element: 'dependency',
        noun: 'dependency',
        verb: 'depends on',
        lost: (item) => `no longer gets ${item} and what it grants`,
        stillResolved: ({ name }, role) => role.roles.has(name),
    },
    privileges: {
        element: 'grant',
        noun: 'granted privilege',
        verb: 'grants',
        lost: (item) => `lacks ${item}`,
        stillResolved: ({ name, grantsOf }, role, base) =>
            grantsOf === null
                ? role.privileges.has(name)
                : [...resolve(base, grantsOf, false).privileges].every((privilege) => role.privileges.has(privilege)),
    },
};

/** The items of a role that both commits have, merged over all its places. */
function roleLists(base: UnitFacts, head: UnitFacts, list: RoleList) {
    return inBoth(base, head, 'privilege').map((role) => ({
        role,
        was: roleItems(base, role.was.name, list) ?? [],
        now: roleItems(head, role.now.name, list) ?? [],
    }));
}

function itemNames(items: RoleItem[]): Set<string> {
    return new Set(items.map(({ name }) => name));
}

/** The markers above the item in every place of the role. */
function itemMarkers(name: string, list: RoleList, item: string, facts: UnitFacts): Marker[] {
    return (facts.members.privilege.get(name) ?? []).flatMap((place) =>
        place[list].filter((candidate) => candidate.name === item).flatMap(({ markers }) => markers),
    );
}

/** The items that a role no longer lists, and whether the role at the head still resolves to each of them. */
function droppedItems(base: UnitFacts, head: UnitFacts, list: RoleList) {
    return roleLists(base, head, list).flatMap(({ role, was, now }) => {
        const kept = itemNames(now);
        const resolved = resolve(head, role.now.name, true);

        return was
            .filter(({ name }) => !kept.has(name))
            .map((item) => ({
                ...keptElement(role, `/${ROLE_LISTS[list].element}:${item.name}`),
                item: item.name,
                grantsOf: item.grantsOf,
                stillResolved: ROLE_LISTS[list].stillResolved(item, resolved, base),
            }));
    });
}

/** An item that a role no longer resolves to, which a `@deprecated` marker above it announces. */
function roleItemMissing(list: RoleList): Rule {
    const { element, noun, verb, lost } = ROLE_LISTS[list];

    return rule({
        id: `privilege_${element}_missing`,
        group: 'Break',
        acrossUnits: hasSharedNames('privilege'),
        changes: (base, head) => droppedItems(base, head, list).filter(({ stillResolved }) => !stillResolved),
        texts: ({ name, item, grantsOf }, { flags }) => {
            const tag = removalTag(flags);
            const what = itemText({ name: item, grantsOf });

            return {
                headline: `The privilege ${name} no longer ${verb} ${what}`,
                explanation: `The privilege ${name} no longer ${verb} ${what}, so a role that gets ${name} in the role editor from now on ${lost(what)}, and so does a plugin role that depends on ${name}.`,
                fix: `${patternFix('Removal')} Keep ${itemCode({ name: item, grantsOf })} in the ${list} of ${name} and mark it ${scriptComment(tag)}.`,
                marker: scriptComment(tag),
            };
        },
        announcement: {
            rule: 'deprecated_removal',
            subject: ({ item }) => `The ${noun} ${item}`,
            markers: ({ name, item }, facts) => itemMarkers(name, list, item, facts),
            matches: (_change, marker) => announcesRemoval(marker),
        },
    });
}

/** An item that a role no longer lists, but still resolves to through its other items. */
function roleItemIndirect(list: RoleList): Rule {
    const { element, verb } = ROLE_LISTS[list];

    return rule({
        id: `privilege_${element}_indirect`,
        group: 'Info',
        acrossUnits: hasSharedNames('privilege'),
        changes: (base, head) => droppedItems(base, head, list).filter(({ stillResolved }) => stillResolved),
        texts: ({ name, item, grantsOf }) => ({
            explanation: `The privilege ${name} no longer lists ${itemCode({ name: item, grantsOf })}, but still ${verb} ${itemText({ name: item, grantsOf })} through its other dependencies and privileges, so a role that gets ${name} gets the same privileges.`,
        }),
    });
}

/** A role that selects or grants more gives roles that are saved from now on more rights. */
function roleItemsAdded(list: RoleList): Rule {
    const { element, verb } = ROLE_LISTS[list];

    return rule({
        id: `privilege_${element}_added`,
        group: 'Info',
        acrossUnits: hasSharedNames('privilege'),
        changes: (base, head) =>
            roleLists(base, head, list).flatMap(({ role, was, now }) => {
                const known = itemNames(was);
                const added = now.filter(({ name }) => !known.has(name)).map(itemText);

                return added.length === 0 ? [] : [{ ...keptElement(role), added }];
            }),
        texts: ({ name, added }) => ({
            explanation: `The privilege ${name} now also ${verb} ${added.join(', ')}, so a role that gets ${name} in the role editor from now on gets more rights.`,
        }),
    });
}

function markerText(marker: Marker): string {
    return marker.tag === 'deprecated'
        ? `@deprecated tag:${marker.version}`
        : `@bc-change ${marker.kind} version:${marker.version}`;
}

/** `v6.8.0` gives `UPGRADE-6.8.md`. */
function upgradeFile({ version }: Marker): string {
    return `UPGRADE-${version.slice(1).split('.').slice(0, 2).join('.')}.md`;
}

/** A marker that names a parameter is about that parameter, which is an element of its own. */
function parameterOf(marker: Marker): string {
    const parameter = marker.tag === 'bc-change' ? marker.parameters.parameter : undefined;

    return parameter === undefined ? '' : `/param:${parameter}`;
}

function newMarkers(base: UnitFacts, head: UnitFacts, tag: Marker['tag']) {
    return KINDS.flatMap((kind): Kept[] => inBoth(base, head, kind)).flatMap((member) => {
        const known = new Set(ownMarkers(member.was, base).map(serialized));

        return ownMarkers(member.now, head)
            .filter((marker) => marker.tag === tag && !known.has(serialized(marker)))
            .map((marker) => ({ member, marker }));
    });
}

function markerAdded(id: string, tag: Marker['tag'], announces: string): Rule {
    return rule({
        id,
        group: 'Info',
        changes: (base, head) =>
            newMarkers(base, head, tag).map(({ member, marker }) => ({
                ...keptElement(member, parameterOf(marker)),
                marker: markerText(marker),
                version: marker.version,
                upgradeFile: upgradeFile(marker),
            })),
        texts: ({ kind, marker, version, upgradeFile: file }) => ({
            explanation: `The ${label(kind)} now carries ${marker}, so ${announces} in ${version} is announced.`,
            fix: `add an upgrade note for it to ${file}.`,
        }),
    });
}

/** @private */
export const MEMBER_RULES: readonly Rule[] = [
    ...KINDS.map(memberMissing),
    ...KINDS.filter((kind) => COMING_AND_GOING[kind].isAddition).map(memberAdded),
    // A member of the template carries no comment of its own, so it cannot become @private. Neither can a member
    // that extensions reach through the Extension SDK, which is public whatever its comment says.
    ...KINDS.filter((kind) => !MEMBER_KINDS[kind].fromTemplate && !isSdkKind(kind)).map(memberBecamePrivate),
    propNowRequired,
    propDefaultChanged,
    ...TYPED_KINDS.map(retyped),
    typeWidened,
    methodSignatureChanged,
    paramMissing,
    paramNowRequired,
    paramDefaultChanged,
    paramAdded,
    methodParamRenamed,
    refTargetChanged,
    positionKindChanged,
    routeParentChanged,
    ...PARAMETER_CHANGES.map(parameterRule),
    routePathChanged,
    routeComponentChanged,
    snippetParamAdded,
    snippetListChanged,
    snippetParamMissing,
    snippetPluralFormsChanged,
    privilegeParentChanged,
    privilegeCategoryChanged,
    roleItemMissing('dependencies'),
    roleItemMissing('privileges'),
    roleItemIndirect('dependencies'),
    roleItemIndirect('privileges'),
    roleItemsAdded('dependencies'),
    roleItemsAdded('privileges'),
    markerAdded('deprecation_added', 'deprecated', 'its removal'),
    markerAdded('bc_change_added', 'bc-change', 'this change'),
];
