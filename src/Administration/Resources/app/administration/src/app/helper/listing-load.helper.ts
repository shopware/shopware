/**
 * @sw-package framework
 */
import { onScopeDispose } from 'vue';

type LoadingListPage = {
    isLoading: boolean;
    $refs: Record<string, unknown>;
    getList: (options: { silent: true }) => unknown;
};

type InlineEditGrid = {
    currentInlineEditId: string;
    itemIdentifierProperty: string;
    records: Record<string, unknown>[] | null;
};

/**
 * Guards the loads of a list page whose grid is the ref `gridRef`. Create it in `data()`.
 * - Only the latest load writes its rows and ends the loading state,
 *   so an earlier load that finishes later can't overwrite them.
 *   If the latest load fails, the newest load that is still running becomes the latest, unless rows were written since.
 * - A silent load doesn't replace the rows while a row is in inline edit, so the merchant's edit stays.
 *   Pass the result of the edit's save or cancel handler to `afterInlineEdit`: once it settles, the page loads silently.
 *   The held-back load resolves after that load, so the entity change refetch that awaits it goes on with the new rows.
 *
 * `start()` shows the loading state of a normal load. If that load may write its rows, the `end(writeRows)` of the load
 * it returns calls `writeRows` and ends the loading state. It resolves whether it did. A load that fails calls its
 * `fail()` instead. Pass the steps before the load's search to its `endOnFailure`.
 *
 * @private
 */
export function createListingLoads(page: LoadingListPage, gridRef: string) {
    let started = 0;
    let latest = 0;
    // The loads started since the last written rows that haven't ended yet, oldest first.
    let running: number[] = [];
    // Set while silent loads are held back during an inline edit.
    let heldBack: Promise<false> | null = null;
    let resolveHeldBack = () => {};

    function isInlineEditing(): boolean {
        const grid = page.$refs[gridRef] as InlineEditGrid | undefined;
        // While the grid loads, its rows are unmounted, and no edit can be saved or cancelled.
        if (page.isLoading || !grid?.currentInlineEditId) return false;

        // The grid keeps the edited row's ID when the merchant pages away, but that edit can't be saved or cancelled.
        return !!grid.records?.some((record) => record[grid.itemIdentifierProperty] === grid.currentInlineEditId);
    }

    function resolveHeldBackLoads(): void {
        resolveHeldBack();
        heldBack = null;
    }

    async function loadHeldBackRows(): Promise<void> {
        if (!heldBack) return;

        // They resolve once this load has written its rows. Loads held back from now on wait for the next edit.
        const resolveLoads = resolveHeldBack;
        resolveHeldBack = () => {};
        heldBack = null;
        try {
            await page.getList({ silent: true });
        } catch (error) {
            // Missed rows only stay stale until the next load.
            Shopware.Utils.debug.error('Listing load', error);
        } finally {
            resolveLoads();
        }
    }

    // Outside a component, as when a test calls `data()`, nothing unmounts.
    onScopeDispose(resolveHeldBackLoads, true);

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
                if (silent && isInlineEditing()) {
                    heldBack ??= new Promise((resolve) => {
                        resolveHeldBack = () => resolve(false);
                    });
                    return heldBack;
                }

                running = [];
                const rowsWritten = writeRows();
                page.isLoading = false;
                // Held-back loads go on with the rows this load wrote.
                await rowsWritten;
                resolveHeldBackLoads();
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

        afterInlineEdit(edit: unknown): Promise<void> {
            // A plugin's save handler may return nothing instead of the save's promise.
            return Promise.resolve(edit).then(loadHeldBackRows, loadHeldBackRows);
        },
    });
}
