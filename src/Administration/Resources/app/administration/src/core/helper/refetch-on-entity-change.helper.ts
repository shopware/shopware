/**
 * @sw-package framework
 */

/**
 * Calls `refetch` when apps report changes to `entity`, one call at a time: whatever arrives during a
 * call leads to exactly one more call after it. A failed call is logged. Returns a function that stops
 * listening and drops a queued call.
 *
 * @private
 */
export function refetchOnEntityChange(entity: string, refetch: () => Promise<void>): () => void {
    let running = false;
    let queued = false;
    let stopped = false;

    async function run(): Promise<void> {
        running = true;

        do {
            queued = false;
            try {
                // eslint-disable-next-line no-await-in-loop -- refetches must not overlap
                await refetch();
            } catch (error) {
                // A missed refetch only leaves stale rows until the next load.
                Shopware.Utils.debug.error('Entity change refetch', error);
            }
        } while (queued && !stopped);

        running = false;
    }

    const unsubscribe = Shopware.Service('entityChangeService').subscribe(entity, () => {
        if (running) {
            queued = true;
            return;
        }

        void run();
    });

    return () => {
        stopped = true;
        unsubscribe();
    };
}
