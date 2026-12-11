/**
 * @sw-package framework
 *
 * A component that takes a position identifier can render positions of its own from it, as `mt-card` renders
 * `<id>__before` and `<id>__after` with an `sw-extension-component-section`. A component that puts a position
 * identifier on such a host offers those positions too, because an extension names them without the host. They
 * follow the relays of the host, also through a host that hands the identifier on to another one, as `sw-card`
 * does to `mt-card`. A component that renders the host without an identifier offers what the host renders from
 * the default of its prop.
 */
import { byCodePoint } from '../../helpers/code-point-order';
import { FLAG_STATES, inBothStates, mergeStates, perState } from '../../model/flag-states';
import type { FlagStates } from '../../model/flag-states';
import { goesOnFromHostPath, hostPath, isKind } from '../../model/members';
import type { Member } from '../../model/members';
import type { ComponentUnit } from '../../model/model';
import { dynamicPositionNote, placeKey, POSITION_PROP, stringLiteral } from './template-members';
import type { BareHost, Relay } from './template-members';

/**
 * Where a position identifier that a host takes ends up: `host` is the path of the elements, outermost first, and
 * `deprecations` are those of every step on the way.
 */
type Route = Pick<Relay, 'suffix' | 'host' | 'states' | 'deprecations'>;

/** @private */
export interface ReadComponent {
    unit: ComponentUnit;
    relays: Relay[];
    bare: BareHost[];
}

/** The way through `outer` and then through `inner`. */
function joined(outer: Route, inner: Route): Route {
    return {
        suffix: `${outer.suffix}${inner.suffix}`,
        host: hostPath(outer.host, inner.host),
        states: inBothStates(outer.states, inner.states),
        deprecations: [
            ...outer.deprecations,
            ...inner.deprecations,
        ],
    };
}

function exists({ states }: { states: FlagStates }): boolean {
    return FLAG_STATES.some((state) => states[state]);
}

function outside(states: FlagStates): FlagStates {
    return perState((state) => !states[state]);
}

function inAnyOf(items: { states: FlagStates }[]): FlagStates {
    return perState((state) => items.some(({ states }) => states[state]));
}

class Relays {
    private readonly components: ReadonlyMap<string, ReadComponent>;

    public constructor(components: ReadComponent[]) {
        this.components = new Map(components.map((component) => [component.unit.name, component]));
    }

    /**
     * The relays of the component in the states that they hand the identifier on in: a binding where the
     * component declares the prop, a `v-bind="$attrs"` where it does not.
     */
    public followed(name: string): Relay[] {
        const prop = this.prop(name, new Set())?.states ?? perState(() => false);

        return (this.components.get(name)?.relays ?? [])
            .map((relay) => ({ ...relay, states: inBothStates(relay.states, relay.via === 'prop' ? prop : outside(prop)) }))
            .filter(exists);
    }

    /** A host on the way to itself adds nothing more. */
    public routesOf(host: string, seen: ReadonlySet<string> = new Set()): Route[] {
        if (seen.has(host)) {
            return [];
        }

        return this.followed(host).flatMap((relay): Route[] => [
            relay,
            ...this.routesOf(relay.host, new Set([...seen, host])).map((inner) => joined(relay, inner)),
        ]);
    }

    /** The identifier that the host renders with when it gets none: a static string default of its prop. */
    public defaultOf(host: string): { name: string; states: FlagStates } | undefined {
        const prop = this.prop(host, new Set());
        const name = prop?.default.kind === 'value' ? stringLiteral(prop.default.text) : undefined;

        return prop === undefined || !name ? undefined : { name, states: prop.states };
    }

    private prop(name: string, seen: Set<string>): Member<'prop'> | undefined {
        const unit = this.components.get(name)?.unit;

        if (unit === undefined || seen.has(name)) {
            return undefined;
        }

        const own = unit.members.filter(isKind('prop')).find((member) => member.name === POSITION_PROP);

        return own ?? (unit.extends === null ? undefined : this.prop(unit.extends, seen.add(name)));
    }
}

/**
 * The places of a position on its host. A host that hands an identifier on unchanged puts it on the element at the
 * end of that way, which says what an extension can add there. `offersOwn` keeps the place on the host in the
 * states that no such way covers. A place on the way of a host goes away with a deprecated block of that host.
 */
function placesOf(position: Member<'position'>, routes: Route[], offersOwn: boolean): Member<'position'>[] {
    const ends = routes.filter(
        (route) => !routes.some((other) => other.suffix === route.suffix && goesOnFromHostPath(other.host, route.host)),
    );
    const start: Route = {
        suffix: '',
        host: position.host,
        states: position.states,
        deprecations: position.hostDeprecations,
    };
    const onHost = {
        ...position,
        states: inBothStates(position.states, outside(inAnyOf(ends.filter(({ suffix }) => suffix === '')))),
    };

    return [
        ...(offersOwn ? [onHost] : []),
        ...ends.map((route) => {
            const { suffix, host, states, deprecations } = joined(start, route);

            return { ...position, name: `${position.name}${suffix}`, host, states, hostDeprecations: deprecations };
        }),
    ].filter(exists);
}

/** What a host that the component renders without an identifier offers with the default of its prop. */
function fromDefault(bare: BareHost, relays: Relays): Member<'position'>[] {
    const fallback = relays.defaultOf(bare.host);

    if (fallback === undefined) {
        return [];
    }

    const position: Member<'position'> = {
        ...bare,
        kind: 'position',
        name: fallback.name,
        identifier: null,
        markers: [],
        isPrivate: false,
        hostDeprecations: [],
        states: inBothStates(bare.states, fallback.states),
    };

    return placesOf(position, relays.routesOf(bare.host), false);
}

/** A binding of the prop in a component that does not declare it gets its value at runtime. */
function unresolvedNotes({ unit, relays: own }: ReadComponent, relays: Relays): string[] {
    const followed = new Set(relays.followed(unit.name).map(({ expression }) => expression));

    return own
        .filter((relay) => relay.via === 'prop' && !followed.has(relay.expression))
        .map(({ expression }) => dynamicPositionNote(expression));
}

/**
 * @private
 *
 * The components with the positions that the hosts of their position identifiers render.
 */
export function withRelayedPositions(components: ReadComponent[]): ComponentUnit[] {
    const relays = new Relays(components);

    return components.map((component) => {
        const { unit, bare } = component;
        const ownPositions = unit.members.filter(isKind('position'));
        const positions = [
            ...ownPositions.flatMap((position) => placesOf(position, relays.routesOf(position.host), true)),
            ...bare.flatMap((host) => fromDefault(host, relays)),
        ];
        const notes = unresolvedNotes(component, relays);

        return {
            ...unit,
            members: [
                ...unit.members.filter((member) => member.kind !== 'position'),
                ...mergeStates(positions, placeKey),
            ],
            notes: [...unit.notes, ...notes].sort(byCodePoint),
        };
    });
}
