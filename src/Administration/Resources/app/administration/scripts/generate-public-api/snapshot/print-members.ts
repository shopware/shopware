/**
 * @sw-package framework
 *
 * Prints the sections of a report that list the members of a unit, one line per member.
 */
import { byCodePoint } from '../helpers/code-point-order';
import { blockLabel } from '../model/blocks';
import type { FlagContext } from '../model/flag-states';
import {
    enclosingNames,
    hasSharedNames,
    isKind,
    KINDS,
    MEMBER_KINDS,
    namePath,
    positionKind,
    propType,
} from '../model/members';
import type { CallableKind, DefaultValue, Member, MemberKind, Parameter, RoleItem } from '../model/members';
import { flagStateMarker, line, markerLabels } from './report-outline';
import type { Line, Section } from './report-outline';

const UNTYPED = 'any';

/**
 * @private
 *
 * The kinds whose sections stand before or after the blocks of a report, in the order of the sections.
 */
export function kindsPlaced(placement: (typeof MEMBER_KINDS)[MemberKind]['placement']): MemberKind[] {
    return KINDS.filter((kind) => MEMBER_KINDS[kind].placement === placement);
}

/** The default as the source writes it, `factory` for a factory, `null` without one. */
function defaultText(value: DefaultValue): string | null {
    if (value.kind === 'none') {
        return null;
    }

    return value.kind === 'value' ? value.text : 'factory';
}

function parameterText({ name, type, default: value, optional, rest }: Parameter): string {
    const typeText = type ?? (rest ? `${UNTYPED}[]` : UNTYPED);
    const fallback = defaultText(value);

    return `${rest ? '...' : ''}${name}${optional ? '?' : ''}: ${typeText}${fallback === null ? '' : ` = ${fallback}`}`;
}

function propText(prop: Member<'prop'>): string {
    const fallback = defaultText(prop.default);

    return `${prop.name}${prop.required ? '' : '?'}: ${propType(prop) ?? UNTYPED}${fallback === null ? '' : `  default=${fallback}`}`;
}

/** A member without a signature in the source takes whatever it is called with. */
function parametersText(parameters: Parameter[] | null): string {
    return parameters === null ? `...args: ${UNTYPED}[]` : parameters.map(parameterText).join(', ');
}

function returnText({ returns, returnsPromise }: Member<CallableKind>): string {
    return returns ?? (returnsPromise ? `Promise<${UNTYPED}>` : UNTYPED);
}

/** A nested data key is printed below its parent, indented once per level, with its own name only. */
function dataText(member: Member<'data'>): string {
    const path = namePath(member);

    return `${'  '.repeat(path.length - 1)}${path.at(-1)}: ${member.nested ? 'object' : UNTYPED}`;
}

function valueText({ name, type }: { name: string; type: string | null }): string {
    return `${name}: ${type ?? UNTYPED}`;
}

function callableText(callable: Member<CallableKind>): string {
    return `${callable.name}(${parametersText(callable.parameters)}): ${returnText(callable)}`;
}

/** What a line says about its member besides the name: `key=value` for a value that is set, the key for a flag. */
function optionTexts(options: Record<string, string | boolean | null>): string[] {
    return Object.entries(options).flatMap(([key, value]) => {
        if (value === null || value === false) {
            return [];
        }

        return [value === true ? key : `${key}=${value}`];
    });
}

/** A child route is printed below the route above it, indented once per level. */
function routeText({ name, path, ancestors, component, ...route }: Member<'route'>): string {
    return [
        `${'  '.repeat(ancestors.length)}${name}`,
        path,
        ...(component === null ? [] : [`-> ${component}`]),
        ...optionTexts({
            redirect: route.redirect,
            alias: route.alias,
            privilege: route.privilege,
            parentPath: route.parentPath,
            appSystemView: route.appSystemView,
            coreRoute: route.coreRoute,
            propsMapper: route.hasPropsMapper,
        }),
    ].join('  ');
}

/** A key with its placeholders, its number of plural forms when it has several, and `list` for an array of texts. */
function snippetText({ name, placeholders, forms, list }: Member<'snippet'>): string {
    return [
        name,
        ...(placeholders.length === 0 ? [] : [`{${placeholders.join(', ')}}`]),
        ...(forms > 1 ? [`plural/${forms}`] : []),
        ...(list ? ['list'] : []),
    ].join('  ');
}

const MEMBER_TEXTS: { [Kind in MemberKind]: (member: Member<Kind>) => string } = {
    mixin: ({ name }) => name,
    inject: ({ name, from }) => (from === name ? name : `${name} from ${from}`),
    provide: ({ name }) => `${name}: ${UNTYPED}`,
    prop: propText,
    emit: ({ name, payload }) => `${name}(${parametersText(payload)})`,
    slot: ({ name, scope, block }) =>
        `${name}  ${scope.length === 0 ? '{}' : `{ ${scope.join(', ')} }`}  block=${blockLabel(block)}`,
    data: dataText,
    computed: valueText,
    state: valueText,
    getter: valueText,
    property: valueText,
    method: callableText,
    action: callableText,
    route: routeText,
    navigation: ({ name, path, parent, privilege }) => [name, ...optionTexts({ path, parent, privilege })].join('  '),
    snippet: snippetText,
    filter: callableText,
    directive: ({ name }) => name,
    privilege: ({ name, category, parent }) => [name, ...optionTexts({ category, parent })].join('  '),
    position: ({ name, host, block }) => `${name}  ${positionKind(host)}  host=${host}  block=${blockLabel(block)}`,
    dataset: ({ name, path }) => (path === null ? name : `${name}  path=${path}`),
    ref: ({ name, target, list, block }) => `${name}  -> ${target}${list ? '  list' : ''}  block=${blockLabel(block)}`,
};

/** The names a member is sorted by, the outermost first. */
function sortPath(member: Member): string[] {
    return [...enclosingNames(member), member.name];
}

function byName(a: Member, b: Member): number {
    const pathA = sortPath(a);
    const pathB = sortPath(b);
    const differs = pathA.findIndex((part, index) => part !== pathB[index]);

    return differs === -1 || differs >= pathB.length
        ? pathA.length - pathB.length
        : byCodePoint(pathA[differs], pathB[differs]);
}

/**
 * By name, a nested data key and a child route directly below their parent. Of two places of one name, the one
 * of the current state comes first.
 */
function inSectionOrder(a: Member, b: Member): number {
    return byName(a, b) || Number(b.states.current) - Number(a.states.current);
}

/** What a private unit adds to the line of a member that is public API there. */
function privateUnitMarkers({ kind, isPrivate }: Pick<Member, 'kind' | 'isPrivate'>): Pick<Line, 'privateUnitMarkers'> {
    return hasSharedNames(kind) ? { privateUnitMarkers: isPrivate ? [] : ['public'] } : {};
}

function memberLine<Kind extends MemberKind>(member: Member<Kind>, flags: FlagContext): Line {
    const text = (MEMBER_TEXTS[member.kind] as (member: Member<Kind>) => string)(member);

    return {
        ...line(
            `  ${text}`,
            flagStateMarker(member.states, flags),
            ...markerLabels(member.markers),
            member.isPrivate ? 'private' : null,
        ),
        ...privateUnitMarkers(member),
    };
}

function roleItemLines(label: string, items: RoleItem[]): Line[] {
    return [...items]
        .sort((a, b) => byCodePoint(a.name, b.name))
        .map(({ name, markers }) => ({
            ...line(`    ${label}  ${name}`, ...markerLabels(markers)),
            privateUnitMarkers: [],
        }));
}

/** The lines below the line of a member, one per item that a role selects or grants. */
const MEMBER_DETAILS: { [Kind in MemberKind]?: (member: Member<Kind>) => Line[] } = {
    privilege: ({ dependencies, privileges }) => [
        ...roleItemLines('dependency', dependencies),
        ...roleItemLines('privilege', privileges),
    ],
};

function memberLines<Kind extends MemberKind>(member: Member<Kind>, flags: FlagContext): Line[] {
    const details = MEMBER_DETAILS[member.kind] as ((member: Member<Kind>) => Line[]) | undefined;

    return [
        memberLine(member, flags),
        ...(details?.(member) ?? []),
    ];
}

/** The mixins of a component are one line, in the order the component applies them. */
function mixinLines(mixins: Member<'mixin'>[]): Line[] {
    return mixins.length === 0 ? [] : [line(`  ${mixins.map(({ name }) => name).join(', ')}`)];
}

/**
 * @private
 *
 * One section per kind of `kinds`, in that order. A kind the unit has no members of gives an empty section.
 */
export function memberSections(members: Member[], kinds: readonly MemberKind[], flags: FlagContext): Section[] {
    return kinds.map((kind) => {
        const ofKind = members.filter(isKind(kind));

        return {
            heading: MEMBER_KINDS[kind].heading,
            lines:
                kind === 'mixin'
                    ? mixinLines(members.filter(isKind('mixin')))
                    : [...ofKind].sort(inSectionOrder).flatMap((member) => memberLines(member, flags)),
        };
    });
}
