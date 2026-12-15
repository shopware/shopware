/**
 * @sw-package framework
 */

/**
 * Calls `refetch` when apps report changes to `entity`, one call at a time: whatever arrives during a
 * call leads to exactly one more call after it. Returns a function that stops listening.
 *
 * @private
 */
export function refetchOnEntityChange(entity: string, refetch: () => Promise<void>): () => void {
    let running = false;
    let queued = false;

    async function run(): Promise<void> {
        running = true;

        do {
            queued = false;
            // eslint-disable-next-line no-await-in-loop -- refetches must not overlap
            await refetch();
        } while (queued);

        running = false;
    }

    return Shopware.Service('entityChangeService').subscribe(entity, () => {
        if (running) {
            queued = true;
            return;
        }

        void run();
    });
}
