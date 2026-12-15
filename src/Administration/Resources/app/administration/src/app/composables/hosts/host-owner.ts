/**
 * @sw-package framework
 *
 * @experimental stableVersion:v6.9.0 feature:ADMIN_COMPOSITION_API_EXTENSION_SYSTEM
 */

/**
 * Who registered a hook. Every hook a single override registers shares one owner, so a hook that
 * throws can take exactly that override out of the run while core and other plugins carry on.
 *
 * @private
 */
export type HostOwner = {
    readonly name: string;
};

/**
 * The owner of hooks registered outside an override, for example by the base component itself.
 *
 * @private
 */
const CORE_OWNER: HostOwner = Object.freeze({ name: 'core' });

let currentOwner: HostOwner | null = null;

/**
 * Runs `callback` with `owner` as the owner of every hook registered during the call.
 * The extension system wraps each override callback in this, so hook registration needs no extra
 * argument in plugin code.
 *
 * @private
 */
export function runAsHostOwner<T>(owner: HostOwner, callback: () => T): T {
    const previousOwner = currentOwner;
    currentOwner = owner;

    try {
        return callback();
    } finally {
        currentOwner = previousOwner;
    }
}

/**
 * The owner a hook registered right now belongs to.
 *
 * @private
 */
export function getCurrentHostOwner(): HostOwner {
    return currentOwner ?? CORE_OWNER;
}

/**
 * Creates the owner for the override at `index` in a component's override list.
 *
 * @private
 */
export function createOverrideOwner(componentName: string, index: number): HostOwner {
    return Object.freeze({ name: `${componentName} override #${index + 1}` });
}

/**
 * Reports a hook that threw or returned something unusable. Either is treated as a bug, not a
 * decision: the owner is skipped for the rest of the run instead of failing it. `stop()` is the way
 * to end a run on purpose.
 *
 * @private
 */
export function reportHookError(hostId: string, hook: string, owner: HostOwner, error: unknown): void {
    console.error(`[host ${hostId}] "${hook}" of ${owner.name} failed and is skipped for this run.`, error);
}
