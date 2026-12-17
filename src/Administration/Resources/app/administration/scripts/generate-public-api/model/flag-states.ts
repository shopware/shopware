/**
 * @sw-package framework
 *
 * The snapshot covers two flag states: `current`, with the major flags off, and `major`, with them on.
 * An element of the model carries the states it exists in. `read/flag-conditions.ts` decides them from the
 * feature checks around a piece of source.
 */
import { isSameFlag, majorFlagsOf, releasedFlagsOf, versionOfFlag } from '../../feature-flags';
import type { FeatureConfig } from '../../feature-flags';
import { byCodePoint } from '../helpers/code-point-order';

/** @private */
export const FLAG_STATES = [
    'current',
    'major',
] as const;

/** @private */
export type FlagState = (typeof FLAG_STATES)[number];

/**
 * @private
 *
 * The flag states in which an element exists.
 */
export type FlagStates = Record<FlagState, boolean>;

/** @private */
export function perState<T>(value: (state: FlagState) => T): Record<FlagState, T> {
    return { current: value('current'), major: value('major') };
}

/** @private */
export const BOTH_STATES: FlagStates = perState(() => true);

/**
 * @private
 *
 * The major flags of one generator run. `majorFlag` is the version flag among them, such as `v6.8.0.0`,
 * and `majorVersion` the release it stands for, `v6.8.0`. A released flag, such as `v6.7.0.0`, is on in both states.
 */
export interface FlagContext {
    majorFlag: string;
    majorVersion: string;
    isMajorFlag(flag: string): boolean;
    isReleasedFlag(flag: string): boolean;
}

/**
 * @private
 *
 * The flags one generator run reads the source with.
 */
export interface FlagOptions {
    /** The feature flags that are on in the major state, for example `v6.8.0.0`. */
    majorFlags: readonly string[];
    /** The flags of a released major, which are on in both states, for example `v6.7.0.0`. */
    releasedFlags?: readonly string[];
}

/**
 * @private
 *
 * The flags of a feature registry, as the generator and the break check read the source with them.
 */
export function flagOptionsOf(config: FeatureConfig): FlagOptions {
    return { majorFlags: majorFlagsOf(config), releasedFlags: releasedFlagsOf(config) };
}

function isOneOf(flags: readonly string[]): (flag: string) => boolean {
    return (flag) => flags.some((candidate) => isSameFlag(candidate, flag));
}

/** @private */
export function createFlagContext({ majorFlags, releasedFlags = [] }: FlagOptions): FlagContext {
    const version = majorFlags.map(versionOfFlag).find((candidate) => candidate !== null);

    if (!version) {
        throw new Error(`None of the major flags is a version flag such as v6.8.0.0: ${majorFlags.join(', ')}`);
    }

    const [major, minor] = version;

    return {
        majorFlag: `v${major}.${minor}.0.0`,
        majorVersion: `v${major}.${minor}.0`,
        isMajorFlag: isOneOf(majorFlags),
        isReleasedFlag: isOneOf(releasedFlags),
    };
}

/** @private */
export function inBothStates(a: FlagStates, b: FlagStates): FlagStates {
    return perState((state) => a[state] && b[state]);
}

/**
 * @private
 *
 * The elements of a unit that exists in `states`: each one in the states it shares with the unit, and none
 * that shares no state with it.
 */
export function existingIn<Element extends { states: FlagStates }>(states: FlagStates, elements: Element[]): Element[] {
    return elements
        .map((element) => ({ ...element, states: inBothStates(states, element.states) }))
        .filter((element) => FLAG_STATES.some((state) => element.states[state]));
}

/**
 * @private
 *
 * The elements that exist in at least one flag state. Source in the legacy branch of a released flag exists in none.
 */
export function existingInSomeState<Element extends { states: FlagStates }>(elements: Element[]): Element[] {
    return existingIn(BOTH_STATES, elements);
}

function inAnyState(a: FlagStates, b: FlagStates): FlagStates {
    return perState((state) => a[state] || b[state]);
}

/**
 * @private
 *
 * One item per key, sorted by key, in the flag states of every item with that key. The first item of a key
 * gives the rest of the entry.
 */
export function mergeStates<Item extends { states: FlagStates }>(items: Item[], key: (item: Item) => string): Item[] {
    const merged = new Map<string, Item>();

    items.forEach((item) => {
        const known = merged.get(key(item));

        merged.set(key(item), known ? { ...known, states: inAnyState(known.states, item.states) } : item);
    });

    return [...merged].sort(([a], [b]) => byCodePoint(a, b)).map(([, item]) => item);
}
