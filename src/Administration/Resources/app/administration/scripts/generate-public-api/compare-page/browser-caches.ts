/**
 * @sw-package framework
 *
 * What the caches of the compare page share: the parts of the Cache Storage they use, and how they stay quiet
 * when the browser refuses it.
 */

/**
 * @private
 *
 * The parts of the Cache Storage of the browser that the page uses.
 */
export interface BrowserCaches {
    open(name: string): Promise<Pick<Cache, 'match' | 'put'>>;
}

/**
 * @private
 *
 * A cache that the browser refuses to open, to read or to fill is a cache without the content.
 */
export function quietly<Value>(work: () => Promise<Value>): Promise<Value | undefined> {
    return work().catch(() => /* A cache only speeds the page up, which then loads from GitHub. */ undefined);
}

/**
 * @private
 *
 * Cache Storage keys are requests, so an entry gets an address that nothing serves.
 */
export function cacheAddress(cache: string, path: string): string {
    return `https://${cache}.invalid/${path}`;
}
