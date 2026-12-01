/**
 * @sw-package framework
 *
 * Keeps the files a check loaded in the Cache Storage of the browser, by the hash git gives their content. The
 * next check then only loads the files that changed.
 */
import { cacheAddress, quietly } from './browser-caches';
import type { BrowserCaches } from './browser-caches';
import { textOf } from './http';
import type { ContentCache } from './remote-source-tree';

const CACHE_NAME = 'public-api-sources-v1';

function keyOf(hash: string): string {
    return cacheAddress('public-api-sources', hash);
}

/**
 * @private
 *
 * `storage` is missing where the page has no secure origin, for example when it is opened as a file. The check
 * then runs without a cache.
 */
export function browserContentCache(storage: BrowserCaches | undefined): ContentCache | undefined {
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
