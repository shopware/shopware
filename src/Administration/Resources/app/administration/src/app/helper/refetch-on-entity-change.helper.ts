/**
 * @sw-package framework
 */
import { onBeforeUnmount, onMounted } from 'vue';
import type { Router } from 'vue-router';
import type { EntityChangeListener } from 'src/app/service/entity-change.service';

/**
 * Hands the changes that apps report to `entity` to `listener` while the calling component is mounted.
 * Call it in `setup()` or `created()`.
 */
function useEntityChangeListener(entity: string, listener: EntityChangeListener): void {
    // Set on mount, before the component can unmount.
    let unsubscribe: () => void;

    onMounted(() => {
        unsubscribe = Shopware.Service('entityChangeService').subscribe(entity, listener);
    });

    onBeforeUnmount(() => unsubscribe());
}

/**
 * Runs `run` for one request at a time, and the latest request wins: whatever is requested during a run
 * leads to exactly one more run after it, with the latest request. A failed run is logged. Once the calling
 * component unmounts, a queued request is dropped. Call it in `setup()` or `created()`.
 * Returns the function that requests a run.
 */
function useLatestWinsRunner<Request = void>(run: (request: Request) => Promise<unknown>): (request: Request) => void {
    let running = false;
    let queued = false;
    let stopped = false;
    let latest: Request;

    async function runQueue(): Promise<void> {
        running = true;

        do {
            queued = false;
            try {
                await run(latest);
            } catch (error) {
                // A missed refetch only leaves stale data until the next load.
                Shopware.Utils.debug.error('Entity change refetch', error);
            }
        } while (queued && !stopped);

        running = false;
    }

    onBeforeUnmount(() => {
        stopped = true;
    });

    return (request: Request): void => {
        latest = request;

        if (running) {
            queued = true;
            return;
        }

        void runQueue();
    };
}

/**
 * Calls `refetch` one call at a time: whatever is requested during a call leads to exactly one more call
 * after it, with the latest request. A failed call is logged. `stop` drops a queued call and ignores
 * later requests.
 *
 * @private
 */
export function createRefetchQueue<Request = void>(
    refetch: (request: Request) => Promise<unknown>,
): { request: (request: Request) => void; stop: () => void } {
    let running = false;
    let queued = false;
    let stopped = false;
    let latest: Request;

    async function run(): Promise<void> {
        running = true;

        do {
            queued = false;
            try {
                await refetch(latest);
            } catch (error) {
                // A missed refetch only leaves stale rows until the next load.
                Shopware.Utils.debug.error('Entity change refetch', error);
            }
        } while (queued && !stopped);

        running = false;
    }

    return {
        request(request: Request): void {
            if (stopped) {
                return;
            }

            latest = request;

            if (running) {
                queued = true;
                return;
            }

            void run();
        },
        stop(): void {
            stopped = true;
        },
    };
}

/**
 * The listing state that a refetch reads and writes: the component of the `listing` mixin and the state of
 * `useListing` both provide it.
 *
 * @private
 */
export type RefetchedListing = {
    page: number;
    readonly limit: number;
    readonly maxPage: number;
    readonly disableRouteParams: boolean;
    /** The full path of the route a refetch is writing: the route watcher leaves the load of that one route to the refetch. */
    refetchRoute: string | null;
    getList: (options: { silent: true }) => void | Promise<void>;
};

/**
 * While the calling list page is mounted, refetches it when apps report changes to `entity`: silently,
 * through `getList({ silent: true })` with its current criteria, one refetch at a time. If deletions empty
 * the current page, the refetch goes back one page, as silently. Call it in `setup()` or `created()`.
 *
 * @private
 */
export function useListingRefetch(entity: string, listing: RefetchedListing, router: Router): void {
    async function goBackOnePage(): Promise<void> {
        listing.page -= 1;

        if (!listing.disableRouteParams) {
            const location = { query: { ...router.currentRoute.value.query, page: listing.page, limit: listing.limit } };
            listing.refetchRoute = router.resolve(location).fullPath;

            try {
                await router.replace(location);
            } finally {
                listing.refetchRoute = null;
            }
        }

        await listing.getList({ silent: true });
    }

    // Once unmounted, the current route can belong to another page: a running refetch must not change it.
    let unmounted = false;
    onBeforeUnmount(() => {
        unmounted = true;
    });

    const requestRefetch = useLatestWinsRunner(async () => {
        await listing.getList({ silent: true });

        // Deletions can empty the current page.
        if (!unmounted && listing.page > 1 && listing.page > listing.maxPage) {
            await goBackOnePage();
        }
    });

    useEntityChangeListener(entity, () => requestRefetch());
}
