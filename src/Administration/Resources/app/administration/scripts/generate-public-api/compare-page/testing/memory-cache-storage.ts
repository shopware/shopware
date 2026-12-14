/**
 * @sw-package framework
 *
 * A Cache Storage in memory, for the specs of the caches of the compare page.
 */
import type { BrowserCaches } from '../browser-caches';
import { respond } from './http-response';

// The jsdom of the specs has no Response, and every browser has one.
Object.assign(globalThis, {
    Response: function Response(body: string) {
        return respond(body);
    },
});

type OpenedCache = Awaited<ReturnType<BrowserCaches['open']>>;

/** @private */
export function storageWith(open: () => Promise<OpenedCache>): BrowserCaches {
    return { open };
}

function memoryCache(): OpenedCache {
    const responses = new Map<RequestInfo | URL, Response>();

    return {
        match: (key: RequestInfo | URL) => Promise.resolve(responses.get(key)),
        put: (key: RequestInfo | URL, response: Response) => {
            responses.set(key, response);

            return Promise.resolve();
        },
    };
}

/** @private */
export function memoryCacheStorage(): BrowserCaches {
    const caches = new Map<string, OpenedCache>();

    return {
        open(name) {
            const cache = caches.get(name) ?? memoryCache();

            caches.set(name, cache);

            return Promise.resolve(cache);
        },
    };
}
