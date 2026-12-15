/**
 * @sw-package framework
 */

/**
 * The list page whose loads `createListingLoads` guards.
 *
 * @private
 */
export type LoadingListPage = {
    isLoading: boolean;
};

/**
 * One load of a list page.
 *
 * @private
 */
export type ListingLoad = {
    /**
     * Ends the load and tells whether it may write its rows: not when a newer load started meanwhile.
     * If it may, it also ends the loading state.
     */
    end: () => boolean;
};

/**
 * The loads of a list page.
 *
 * @private
 */
export type ListingLoads = {
    /** Starts a load: a normal load shows the loading state, a silent one leaves it as it is. */
    start: (options: { silent: boolean }) => ListingLoad;
};

/**
 * Guards the loads of a list page: only the latest load writes its rows and ends the loading state,
 * so an earlier load that finishes later can't overwrite them. Create it in `data()`.
 *
 * @private
 */
export function createListingLoads(page: LoadingListPage): ListingLoads {
    let latest = 0;

    return Object.freeze({
        start({ silent }: { silent: boolean }): ListingLoad {
            latest += 1;
            const load = latest;

            if (!silent) {
                page.isLoading = true;
            }

            return {
                end(): boolean {
                    if (load !== latest) {
                        return false;
                    }

                    page.isLoading = false;
                    return true;
                },
            };
        },
    });
}
