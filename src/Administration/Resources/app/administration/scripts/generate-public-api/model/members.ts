/**
 * @sw-package framework
 *
 * The members of a unit: what the options object of a component declares, what its template offers to
 * `this.$refs`, to slots and to apps, the data sets its script publishes, what the object behind a service
 * holds, the routes and navigation entries of a module, the keys of a snippet folder, and the filters,
 * directives and ACL privileges that the files of a folder register. Every kind is a list of named members, so
 * the printers and the rules of the break check treat them alike and only differ in the details of a kind.
 */
import type { Marker } from '../../../eslint-rules/deprecation-rules/utils/api-markers';
import type { FlagStates } from './flag-states';
import type { SourceLine } from './source-line';

/**
 * @private
 *
 * A parameter of a method or of an emit validator. `type` is the annotation as the source writes it, `null`
 * without one. A destructured parameter is named `arg<position>`, and `pattern` holds its source text, which
 * identifies it at every position. It is `null` for a named parameter.
 */
export interface Parameter {
    name: string;
    pattern: string | null;
    type: string | null;
    default: DefaultValue;
    optional: boolean;
    rest: boolean;
}

/**
 * @private
 *
 * How the break check names a parameter: by its name, a destructured one by its pattern, which stays the same
 * at every position. The pattern is written without spaces, as a marker writes it: `parameter:{id,name}`.
 */
export function parameterId({ name, pattern }: Parameter): string {
    return pattern?.replace(/\s+/g, '') ?? name;
}

/**
 * @private
 *
 * The default of a prop or a parameter: a value as the source writes it, or a factory, whose body is not
 * compared.
 */
export type DefaultValue = { kind: 'none' } | { kind: 'factory' } | { kind: 'value'; text: string };

/**
 * What a kind of the options object knows besides the name. A type of `null` is untyped, which is what a JS
 * member is.
 *
 * - `inject.from`: the key the value is injected by.
 * - `prop.constructors`: the constructors Vue checks a value against, `prop.annotation` the type of a `PropType`
 *   on them. `propType` is what the prop declares of the two.
 * - `emit.payload`: the parameters of the validator, `null` for the array form, which declares none.
 * - `data.nested`: the value is an object literal, whose keys are members of their own named `parent.key`.
 * - `method.parameters`: `null` when the method is no function in the source, for example an imported one.
 * - `method.returnsPromise`: the method is `async`, declares a `Promise` return type, or every `return` hands
 *   back a promise it visibly builds, such as `.then()` or `Promise.all()`. `false` when the declared type or
 *   every returned value is visibly no promise, and `null` when only the type checker knows.
 * - `method.returnsSuper`: every `return` hands back `this.$super()` of the same method, so the method returns
 *   whatever the method it overrides returns.
 * - `method.callsSuper`: the body calls `this.$super()` of the same method somewhere, so what the method it
 *   overrides does still happens.
 */
interface OptionDetails {
    mixin: object;
    inject: { from: string };
    provide: object;
    prop: { constructors: string | null; annotation: string | null; required: boolean; default: DefaultValue };
    emit: { payload: Parameter[] | null };
    data: { nested: boolean };
    computed: { type: string | null };
    method: {
        parameters: Parameter[] | null;
        returns: string | null;
        returnsPromise: boolean | null;
        returnsSuper: boolean;
        callsSuper: boolean;
    };
}

/**
 * What a kind of a plain object knows besides the name. A component declares its values as `data` and
 * `computed` instead.
 *
 * - `property`: a property of the object behind a service. Its type is the annotation of the property, or what
 *   its getter declares to return.
 * - `state`, `getter` and `action`: what a store holds. An action has the details of a method.
 */
interface ObjectDetails {
    property: { type: string | null };
    state: { type: string | null };
    getter: { type: string | null };
    action: OptionDetails['method'];
}

/**
 * @private
 *
 * Where the template holds a member: the block around it, `null` outside of every block.
 */
export interface TemplatePlace {
    block: string | null;
}

/**
 * What extensions reach through the Extension SDK has no component that could hide it, see `isSdkKind`, and a
 * snippet key has no comment that could.
 */
interface AlwaysPublic {
    isPrivate: false;
}

/**
 * What a kind of the template knows besides the name and its place. `ref.list` says that the ref sits inside a
 * `v-for`, so Vue fills it with an array. `position.host` is the element that carries the position identifier,
 * and for a position that a host renders from it the path to the element that renders it, as
 * `mt-card>sw-extension-component-section`. `positionKind` says what an app can add there.
 * `position.identifier` is the identifier that the component gives the first element on the path, `null` for a
 * host that the component renders without one.
 * `position.hostDeprecations` are the `@deprecated` markers of the blocks around that element in the templates of
 * the hosts on the path, empty for a position the component renders itself.
 */
interface TemplateDetails {
    slot: TemplatePlace & { scope: string[] };
    ref: TemplatePlace & { target: string; list: boolean };
    position: TemplatePlace & AlwaysPublic & { host: string; identifier: string | null; hostDeprecations: Marker[] };
}

/**
 * What the script of a component hands to apps while it runs. `dataset` is a data set that the script publishes
 * with `publishData`, named by its id. `dataset.path` is where the component keeps the data, as the source writes
 * it, `null` when the call names no path. `dataset.inMethods` names the entries of `methods` whose bodies publish
 * it, which an extend child can replace. It is `null` when a call stands anywhere else, such as in a lifecycle
 * hook, which Vue runs for the child as well.
 */
interface PublishedDetails {
    dataset: AlwaysPublic & { path: string | null; inMethods: string[] | null };
}

/**
 * What a module registers besides itself.
 *
 * - `route`: a route by its full name, as `$router.push({ name })` takes it. `path` is the full path, with the
 *   prefix of the module and the paths of the routes above it. `ancestors` are the names of those routes, the
 *   outermost first, and none for a top-level route. `component` is the name of the component it renders,
 *   `redirect` the name or the path it redirects to, and `hasPropsMapper` says that a function maps the route to
 *   props. `privilege`, `parentPath` and `appSystemView` are what `meta` holds of them.
 * - `navigation`: an entry of the main menu by its id, which plugins name as the `parent` of their own entries.
 *   `path` is the name of the route it opens.
 */
interface ModuleDetails {
    route: {
        path: string;
        ancestors: string[];
        component: string | null;
        redirect: string | null;
        alias: string | null;
        privilege: string | null;
        parentPath: string | null;
        appSystemView: string | null;
        coreRoute: boolean;
        hasPropsMapper: boolean;
    };
    navigation: { path: string | null; parent: string | null; privilege: string | null };
}

/**
 * What a snippet folder defines. `snippet` is a key of its English snippets, flattened with dots. `placeholders`
 * are the names of its placeholders, `{0}` named `0`, and `forms` the number of its plural forms. `list` says that
 * the value is an array of texts, whose placeholders are those of all of them. The text itself is no API.
 */
interface SnippetDetails {
    snippet: AlwaysPublic & { placeholders: string[]; forms: number; list: boolean };
}

/**
 * @private
 *
 * The placeholders of a text with plural forms that vue-i18n fills from the plural count of `$t`.
 */
export const PLURAL_COUNT_PLACEHOLDERS = [
    'count',
    'n',
];

/**
 * What core registers into a registry of the Administration, by the name plugin code uses it with.
 *
 * - `filter`: a filter of `Shopware.Filter.register`, which plugin code calls like a method.
 * - `directive`: a directive of `Shopware.Directive.register`, which plugin templates use as `v-<name>`.
 * - `privilege`: a role of `addPrivilegeMappingEntry`, named `<key>.<role>`. `category` and `parent` decide
 *   where the role editor shows it, `null` when the entry has no plain string for them. `dependencies` are the
 *   roles it selects with it, and `privileges` what it grants, a call of `getPrivileges` named
 *   `getPrivileges(<role>)`. Both keep the order of the source, which the privileges service resolves them in,
 *   and hold each name once.
 */
interface RegistryDetails {
    filter: OptionDetails['method'];
    directive: object;
    privilege: { category: string | null; parent: string | null; dependencies: RoleItem[]; privileges: RoleItem[] };
}

/**
 * @private
 *
 * A dependency or a privilege of a role, with the markers of the comment above it. `grantsOf` is the role whose
 * privileges a `getPrivileges` call grants, `null` for every other item.
 */
export interface RoleItem {
    name: string;
    markers: Marker[];
    grantsOf: string | null;
}

type MemberDetails = OptionDetails &
    ObjectDetails &
    TemplateDetails &
    PublishedDetails &
    ModuleDetails &
    SnippetDetails &
    RegistryDetails;

/** @private */
export type OptionKind = keyof OptionDetails;

/** @private */
export type TemplateKind = keyof TemplateDetails;

/** @private */
export type PublishedKind = keyof PublishedDetails;

/** @private */
export type MemberKind =
    | OptionKind
    | keyof ObjectDetails
    | TemplateKind
    | PublishedKind
    | keyof ModuleDetails
    | keyof SnippetDetails
    | keyof RegistryDetails;

/**
 * @private
 *
 * The kinds a script declares. Each one has a place in the source that holds its members.
 */
export type DeclaredKind = Exclude<MemberKind, TemplateKind>;

/**
 * @private
 *
 * The kinds in the order of their sections in a report, which stand before or after the blocks. `fromTemplate`
 * kinds are read from the template a component renders, the others from a script. `label` is how a finding
 * names a member of the kind. `inheritedWhenRead` kinds come with what an extend child inherits from the reader:
 * the template ones from the merged template, data sets from `withInheritedDataSets`.
 */
export const MEMBER_KINDS: {
    [Kind in MemberKind]: {
        heading: string;
        label: string;
        placement: 'beforeBlocks' | 'afterBlocks';
        fromTemplate: Kind extends TemplateKind ? true : false;
        inheritedWhenRead: boolean;
    };
} = {
    mixin: { heading: 'mixins', label: 'mixin', placement: 'beforeBlocks', fromTemplate: false, inheritedWhenRead: false },
    inject: {
        heading: 'inject',
        label: 'injection',
        placement: 'beforeBlocks',
        fromTemplate: false,
        inheritedWhenRead: false,
    },
    provide: {
        heading: 'provide',
        label: 'provided value',
        placement: 'beforeBlocks',
        fromTemplate: false,
        inheritedWhenRead: false,
    },
    prop: { heading: 'props', label: 'prop', placement: 'beforeBlocks', fromTemplate: false, inheritedWhenRead: false },
    emit: { heading: 'emits', label: 'event', placement: 'beforeBlocks', fromTemplate: false, inheritedWhenRead: false },
    slot: { heading: 'slots', label: 'slot', placement: 'beforeBlocks', fromTemplate: true, inheritedWhenRead: true },
    data: {
        heading: 'data',
        label: 'data property',
        placement: 'beforeBlocks',
        fromTemplate: false,
        inheritedWhenRead: false,
    },
    computed: {
        heading: 'computed',
        label: 'computed property',
        placement: 'beforeBlocks',
        fromTemplate: false,
        inheritedWhenRead: false,
    },
    state: {
        heading: 'state',
        label: 'state property',
        placement: 'beforeBlocks',
        fromTemplate: false,
        inheritedWhenRead: false,
    },
    getter: {
        heading: 'getters',
        label: 'getter',
        placement: 'beforeBlocks',
        fromTemplate: false,
        inheritedWhenRead: false,
    },
    property: {
        heading: 'properties',
        label: 'property',
        placement: 'beforeBlocks',
        fromTemplate: false,
        inheritedWhenRead: false,
    },
    method: {
        heading: 'methods',
        label: 'method',
        placement: 'beforeBlocks',
        fromTemplate: false,
        inheritedWhenRead: false,
    },
    action: {
        heading: 'actions',
        label: 'action',
        placement: 'beforeBlocks',
        fromTemplate: false,
        inheritedWhenRead: false,
    },
    route: { heading: 'routes', label: 'route', placement: 'beforeBlocks', fromTemplate: false, inheritedWhenRead: false },
    navigation: {
        heading: 'navigation',
        label: 'navigation entry',
        placement: 'beforeBlocks',
        fromTemplate: false,
        inheritedWhenRead: false,
    },
    snippet: {
        heading: 'keys',
        label: 'snippet key',
        placement: 'beforeBlocks',
        fromTemplate: false,
        inheritedWhenRead: false,
    },
    filter: {
        heading: 'signatures',
        label: 'filter',
        placement: 'beforeBlocks',
        fromTemplate: false,
        inheritedWhenRead: false,
    },
    directive: {
        heading: 'names',
        label: 'directive',
        placement: 'beforeBlocks',
        fromTemplate: false,
        inheritedWhenRead: false,
    },
    privilege: {
        heading: 'privileges',
        label: 'privilege',
        placement: 'beforeBlocks',
        fromTemplate: false,
        inheritedWhenRead: false,
    },
    position: {
        heading: 'position-ids',
        label: 'position identifier',
        placement: 'afterBlocks',
        fromTemplate: true,
        inheritedWhenRead: true,
    },
    dataset: {
        heading: 'data-sets',
        label: 'data set',
        placement: 'afterBlocks',
        fromTemplate: false,
        inheritedWhenRead: true,
    },
    ref: { heading: 'refs', label: 'template ref', placement: 'afterBlocks', fromTemplate: true, inheritedWhenRead: true },
};

/** @private */
export const KINDS = Object.keys(MEMBER_KINDS) as MemberKind[];

/**
 * @private
 *
 * The kinds that plugin code calls, with parameters and a return value.
 */
export const CALLABLE_KINDS = [
    'method',
    'action',
    'filter',
] as const satisfies readonly MemberKind[];

/** @private */
export type CallableKind = (typeof CALLABLE_KINDS)[number];

/**
 * @private
 *
 * The kinds whose names all units of a commit share, each with the key that holds its names in `index.json`.
 * Plugin code uses such a name without the unit that holds it, so a private unit does not hide it: only the
 * comment of the member itself makes it private. `throughSdk` marks what an extension reaches through the
 * Extension SDK, which has no such comment and is always public API, and whose name the break check follows when
 * it moves to another component.
 */
export const SHARED_NAMES = {
    position: { indexKey: 'positionIdentifiers', throughSdk: true },
    dataset: { indexKey: 'dataSets', throughSdk: true },
    route: { indexKey: 'routes', throughSdk: false },
    navigation: { indexKey: 'navigation', throughSdk: false },
    snippet: { indexKey: 'snippets', throughSdk: false },
    filter: { indexKey: 'filters', throughSdk: false },
    directive: { indexKey: 'directives', throughSdk: false },
    privilege: { indexKey: 'privileges', throughSdk: false },
} as const satisfies Partial<Record<MemberKind, { indexKey: string; throughSdk: boolean }>>;

/** @private */
export type SharedNameKind = keyof typeof SHARED_NAMES;

/** @private */
export const SHARED_NAME_KINDS = Object.keys(SHARED_NAMES) as SharedNameKind[];

/** @private */
export function hasSharedNames(kind: MemberKind): kind is SharedNameKind {
    return Object.hasOwn(SHARED_NAMES, kind);
}

/** @private */
export type SdkKind = {
    [Kind in SharedNameKind]: (typeof SHARED_NAMES)[Kind]['throughSdk'] extends true ? Kind : never;
}[SharedNameKind];

/** @private */
export function isSdkKind(kind: MemberKind): kind is SdkKind {
    return hasSharedNames(kind) && SHARED_NAMES[kind].throughSdk;
}

/** @private */
export function isPublicApi({ kind, isPrivate }: Pick<Member, 'kind' | 'isPrivate'>, unit: 'public' | 'private'): boolean {
    return !isPrivate && (hasSharedNames(kind) || unit === 'public');
}

/**
 * @private
 *
 * The kinds that a script declares, which `sections` of a unit can hold a line for.
 */
export const DECLARED_KINDS = KINDS.filter((kind): kind is DeclaredKind => !MEMBER_KINDS[kind].fromTemplate);

interface MemberBase {
    name: string;
    at: SourceLine;
    /** The `@deprecated` and `@bc-change` markers in the JSDoc of the member. */
    markers: Marker[];
    /** The JSDoc of the member says `@private`. */
    isPrivate: boolean;
    states: FlagStates;
}

/**
 * @private
 *
 * One member of a unit. `Member<'prop'>` is a prop with its details.
 */
export type Member<Kind extends MemberKind = MemberKind> = {
    [K in Kind]: MemberBase & { kind: K } & MemberDetails[K];
}[Kind];

/**
 * @private
 *
 * The keys from the top of `data()` down to the member: `pagination.limit` gives `['pagination', 'limit']`. The
 * name of every other member is a path of one key, also when it holds a dot, as an inject key may.
 */
export function namePath({ kind, name }: Pick<Member, 'kind' | 'name'>): string[] {
    return kind === 'data' ? name.split('.') : [name];
}

/**
 * @private
 *
 * The full names of the members that a member stands in, the outermost first: the objects of a data key, the
 * routes above a route. A data key has them in its name, a route only with its `ancestors`.
 */
export function enclosingNames({
    kind,
    name,
    ancestors,
}: Pick<Member, 'kind' | 'name'> & Partial<Pick<Member<'route'>, 'ancestors'>>): string[] {
    if (kind === 'route') {
        return ancestors ?? [];
    }

    const path = namePath({ kind, name });

    return path.slice(0, -1).map((_key, index) => path.slice(0, index + 1).join('.'));
}

/**
 * @private
 *
 * The type a prop declares: its `PropType`, or the constructors without one.
 */
export function propType({ annotation, constructors }: Pick<Member<'prop'>, 'annotation' | 'constructors'>): string | null {
    return annotation ?? constructors;
}

/**
 * @private
 *
 * Narrows a member to its kind. The predicate is spelled with `Extract`, which is `Member<Kind>` for every kind.
 */
export function isKind<Kind extends MemberKind>(kind: Kind): (member: Member) => member is Extract<Member, { kind: Kind }> {
    return (member): member is Extract<Member, { kind: Kind }> => member.kind === kind;
}

const POSITION_KINDS = {
    'extension-component-section': 'componentSection',
    card: 'card',
    tabs: 'tabs',
    'extension-teaser-popover': 'teaserPopover',
} as const;

const HOST_STEP = '>';

/**
 * @private
 *
 * The host of a position that a host renders from the identifier it gets: the elements from the outermost one.
 */
export function hostPath(...hosts: string[]): string {
    return hosts.join(HOST_STEP);
}

/** @private */
export function lastHost(host: string): string {
    return host.split(HOST_STEP).at(-1) ?? host;
}

/**
 * @private
 *
 * The path to the host whose template renders the element at the end of the path, `undefined` for an element
 * that the component renders itself.
 */
export function renderingHostPath(host: string): string | undefined {
    const steps = host.split(HOST_STEP);

    return steps.length < 2 ? undefined : hostPath(...steps.slice(0, -1));
}

/**
 * @private
 *
 * The path goes on from the last element of `prefix`.
 */
export function goesOnFromHostPath(host: string, prefix: string): boolean {
    return host.startsWith(`${prefix}${HOST_STEP}`);
}

/**
 * @private
 *
 * The path ends at the last element of `prefix`, or goes on from there.
 */
export function startsWithHostPath(host: string, prefix: string): boolean {
    return host === prefix || goesOnFromHostPath(host, prefix);
}

/** @private */
export type PositionKind = (typeof POSITION_KINDS)[keyof typeof POSITION_KINDS] | 'attribute';

/**
 * @private
 *
 * What an app can add at the host of a position identifier, the last element of its path, whatever a migration
 * calls the element: `sw-tabs`, `mt-tabs` and `sw-tabs-deprecated` all take tabs. `attribute` is every other
 * element, which renders nothing for an app by itself.
 */
export function positionKind(host: string): PositionKind {
    const element = lastHost(host)
        .replace(/^(?:sw|mt)-/, '')
        .replace(/-deprecated$/, '');

    return Object.hasOwn(POSITION_KINDS, element) ? POSITION_KINDS[element as keyof typeof POSITION_KINDS] : 'attribute';
}

/**
 * @private
 *
 * A card or any other element renders nothing for an extension at the position identifier itself, a card only at
 * the positions it renders from it.
 */
export function rendersAtIdentifier(host: string): boolean {
    return ![
        'card',
        'attribute',
    ].includes(positionKind(host));
}

/**
 * @private
 *
 * The parameters in the path of a route, `id` for `/sw/order/detail/:id?`.
 */
export function routeParameters(path: string): string[] {
    return [...path.matchAll(/:([A-Za-z_]\w*)/g)].map(([, name]) => name);
}

/**
 * @private
 *
 * The parameters that the path of a route had and no longer has.
 */
export function lostRouteParameters(was: string, now: string): string[] {
    const kept = new Set(routeParameters(now));

    return routeParameters(was).filter((parameter) => !kept.has(parameter));
}

/** @private */
export function isTemplateMember(member: Member): member is Member<TemplateKind> {
    return MEMBER_KINDS[member.kind].fromTemplate;
}

/**
 * @private
 *
 * The part of an element id that names the member below its unit, `method:onSave`.
 */
export function memberId({ kind, name }: Pick<Member, 'kind' | 'name'>): string {
    return `${kind}:${name}`;
}

/**
 * @private
 *
 * The members of a unit with what the generator could not read. A note is a line of the `notes` section of the
 * report, so a member the snapshot misses is visible there. `sections` holds the line of the place that declares
 * the members of a kind, where a finding about a removed member points to: an option of a component, the class
 * or object behind a service, the script that publishes the data sets, the registration of a module, the
 * English snippets of a folder, or the first registration of a folder of filters, directives or privileges.
 */
export interface UnitMembers {
    members: Member[];
    notes: string[];
    sections: Partial<Record<DeclaredKind, SourceLine>>;
}
