/**
 * @sw-package framework
 */

type LoadingListPage = {
    isLoading: boolean;
};

/**
 * Guards the loads of a list page. Create it in `data()`.
 * Only the latest load writes its rows and ends the loading state,
 * so an earlier load that finishes later can't overwrite them.
 * If the latest load fails, the newest load that is still running becomes the latest, unless rows were written since.
 *
 * `start()` shows the loading state of a normal load. If that load may write its rows, the `end(writeRows)` of the load
 * it returns calls `writeRows` and ends the loading state. It resolves whether it did. A load that fails calls its
 * `fail()` instead. Pass the steps before the load's search to its `endOnFailure`.
 *
 * @private
 */
export function createListingLoads(page: LoadingListPage) {
    let started = 0;
    let latest = 0;
    // The loads started since the last written rows that haven't ended yet, oldest first.
    let running: number[] = [];

    return Object.freeze({
        start({ silent }: { silent: boolean }) {
            started += 1;
            const load = started;
            latest = load;
            running.push(load);
            if (!silent) page.isLoading = true;

            // Ends this load's run and tells whether it is the latest load.
            function stop(): boolean {
                running = running.filter((other) => other !== load);
                return load === latest;
            }

            async function end(writeRows: () => unknown = () => {}): Promise<boolean> {
                if (!stop()) return false;

                running = [];
                const rowsWritten = writeRows();
                page.isLoading = false;
                await rowsWritten;
                return true;
            }

            function fail(): void {
                if (!stop()) return;

                latest = running.at(-1) ?? latest;
                if (running.length === 0) page.isLoading = false;
            }

            return {
                end,
                fail,
                // Resolves like `step`, but if it fails, fails this load first, so that the loading state can end.
                async endOnFailure<T>(step: Promise<T>): Promise<T> {
                    try {
                        return await step;
                    } catch (error) {
                        fail();
                        throw error;
                    }
                },
            };
        },
    });
}
