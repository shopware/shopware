/**
 * @sw-package framework
 *
 * Keeps the files a check loaded in the Cache Storage of the browser, by the hash git gives their content. The
 * next check then only loads the files that changed.
 */
import { textOf } from './http';
import type { ContentCache } from './remote-source-tree';

const CACHE_NAME = 'public-api-sources-v1';

/** Cache Storage keys are requests, so a hash gets an address that nothing serves. */
function keyOf(hash: string): string {
    return `https://public-api-sources.invalid/${hash}`;
}

/** A cache that the browser refuses to open, to read or to fill is a cache without the content. */
function quietly<Value>(work: () => Promise<Value>): Promise<Value | undefined> {
    return work().catch(() => /* The cache only speeds the check up, which then loads the file from GitHub. */ undefined);
}

/**
 * @private
 *
 * `storage` is missing where the page has no secure origin, for example when it is opened as a file. The check
 * then runs without a cache.
 */
export function browserContentCache(storage: CacheStorage | undefined): ContentCache | undefined {
    if (storage === undefined) {
        return undefined;
    }

    const opened = quietly(() => storage.open(CACHE_NAME));

    return {
        get: (hash) =>
            quietly(async () => {
                const response = await (await opened)?.match(keyOf(hash));

                return response === undefined ? undefined : textOf(response);
            }),

        async set(hash, content) {
            await quietly(async () => {
                await (await opened)?.put(keyOf(hash), new Response(content));
            });
        },
    };
}
