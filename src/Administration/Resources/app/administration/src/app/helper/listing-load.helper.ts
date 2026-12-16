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
 *
 * `start()` shows the loading state of a normal load. If that load may write its rows, the `end(writeRows)` of the load
 * it returns ends the loading state and calls `writeRows`. It resolves whether it did. Pass the steps before the load's
 * search to its `endOnFailure`.
 *
 * @private
 */
export function createListingLoads(page: LoadingListPage) {
    let latest = 0;

    return Object.freeze({
        start({ silent }: { silent: boolean }) {
            latest += 1;
            const load = latest;
            if (!silent) page.isLoading = true;

            async function end(writeRows: () => unknown = () => {}): Promise<boolean> {
                if (load !== latest) return false;

                const rowsWritten = writeRows();
                page.isLoading = false;
                await rowsWritten;
                return true;
            }

            return {
                end,
                // Resolves like `step`, but if it fails, ends this load first, so that the loading state can end.
                async endOnFailure<T>(step: Promise<T>): Promise<T> {
                    try {
                        return await step;
                    } catch (error) {
                        await end();
                        throw error;
                    }
                },
            };
        },
    });
}
