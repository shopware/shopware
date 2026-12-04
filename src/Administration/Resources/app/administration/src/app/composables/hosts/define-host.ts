/**
 * @sw-package framework
 *
 * @experimental stableVersion:v6.9.0 feature:ADMIN_COMPOSITION_API_EXTENSION_SYSTEM
 */
import { markRaw } from 'vue';

const HOST_MARKER = Symbol.for('sw-host');

/**
 * Fields every host carries, whether atom or molecule.
 *
 * @private
 */
export type HostIdentity = {
    /** What the host is about, e.g. `criteria` or `deletion`. */
    readonly kind: string;
    /** Names this host in error reports, e.g. `deletion:productListing`. */
    readonly id: string;
};

/**
 * Turns a host factory into a `useXHost(id, options)` composable.
 *
 * The result is marked as a host, which lets the extension system hand it to overrides as it is:
 * `previousState.productListing.deletion.modify(…)`, without unwrapping a ref first. It is also kept
 * out of Vue's reactivity, because a host is a registry of functions, not state to render.
 *
 * @example
 * export const useDeletionHost = defineHost('deletion', createDeletionHost);
 *
 * @private
 */
export function defineHost<TOptions extends unknown[], THost extends object>(
    kind: string,
    create: (id: string, ...options: TOptions) => THost,
): (id: string, ...options: TOptions) => THost & HostIdentity {
    return (id, ...options) => {
        const host = create(`${kind}:${id}`, ...options) as THost & HostIdentity;

        Object.defineProperty(host, 'kind', { value: kind, enumerable: true });
        Object.defineProperty(host, 'id', { value: `${kind}:${id}`, enumerable: true });
        Object.defineProperty(host, HOST_MARKER, { value: true });

        return markRaw(host);
    };
}

/**
 * Whether `value` was created through {@link defineHost}.
 *
 * @private
 */
export function isHost(value: unknown): boolean {
    return typeof value === 'object' && value !== null && (value as Record<symbol, unknown>)[HOST_MARKER] === true;
}
