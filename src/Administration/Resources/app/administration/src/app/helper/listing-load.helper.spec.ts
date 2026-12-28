/**
 * @sw-package framework
 */
import { effectScope } from 'vue';
import { createListingLoads } from './listing-load.helper';

// A page with a row in inline edit, whose loads are created in an effect scope, as in `data()`.
function createLoads(getList = jest.fn()) {
    const grid = { currentInlineEditId: 'shirt-id', itemIdentifierProperty: 'id', records: [{ id: 'shirt-id' }] };
    const page = { isLoading: false, $refs: { grid }, getList };
    const scope = effectScope();
    const loads = scope.run(() => createListingLoads(page, 'grid')) as ReturnType<typeof createListingLoads>;

    return { page, loads, unmount: () => scope.stop() };
}

describe('src/app/helper/listing-load.helper', () => {
    /** @characterization */
    it('lets the latest load write its rows and end the loading state, even a silent one', async () => {
        const { page, loads } = createLoads();
        page.$refs.grid.currentInlineEditId = '';
        const merchantLoad = loads.start({ silent: false });
        const reload = loads.start({ silent: true });
        await merchantLoad.end();

        expect(await reload.end()).toBe(true);
        expect(page.isLoading).toBe(false);
    });

    /** @characterization */
    it('lets the newest load still running write its rows when the latest load fails', async () => {
        const { page, loads } = createLoads();
        const earlierLoad = loads.start({ silent: false });
        const runningLoad = loads.start({ silent: false });
        const failedLoad = loads.start({ silent: true });
        earlierLoad.fail();
        failedLoad.fail();

        expect([page.isLoading, await runningLoad.end()]).toEqual([true, true]);
    });

    /** @characterization */
    it('lets no earlier load write its rows when a load fails after rows were written', async () => {
        const { page, loads } = createLoads();
        const earlierLoad = loads.start({ silent: false });
        await loads.start({ silent: false }).end();
        loads.start({ silent: true }).fail();

        expect([page.isLoading, await earlierLoad.end()]).toEqual([false, false]);
    });

    /** @characterization */
    it('loads the page silently once after an inline edit that held back silent loads, even without its promise', async () => {
        const { page, loads } = createLoads();
        void loads.start({ silent: true }).end();
        void loads.start({ silent: true }).end();

        // A plugin's save handler may return nothing.
        await loads.afterInlineEdit(undefined);
        await loads.afterInlineEdit(Promise.resolve());

        expect(page.getList.mock.calls).toEqual([[{ silent: true }]]);
    });

    /** @characterization */
    it('logs a load after an inline edit that fails', async () => {
        const error = new Error('Network Error');
        const { loads } = createLoads(jest.fn().mockRejectedValue(error));
        const logError = jest.spyOn(Shopware.Utils.debug, 'error').mockImplementation(() => {});
        void loads.start({ silent: true }).end();

        await loads.afterInlineEdit(Promise.reject(new Error('Save failed')));

        expect(logError).toHaveBeenCalledWith('Listing load', error);
    });

    /** @characterization */
    it('resolves a held-back load only after a later load has written its rows', async () => {
        const { loads } = createLoads();
        const steps: string[] = [];
        const heldBackLoad = loads.start({ silent: true }).end();
        void heldBackLoad.then(() => steps.push('held-back load resolved'));

        await loads.start({ silent: false }).end(async () => {
            await Promise.resolve();
            steps.push('rows written');
        });

        expect([await heldBackLoad, steps]).toEqual([false, ['rows written', 'held-back load resolved']]);
    });

    /** @characterization */
    it('resolves a held-back load without loading the page once the page unmounts', async () => {
        const { page, loads, unmount } = createLoads();
        const heldBackLoad = loads.start({ silent: true }).end();

        unmount();
        await loads.afterInlineEdit(Promise.resolve());

        expect(await heldBackLoad).toBe(false);
        expect(page.getList).not.toHaveBeenCalled();
    });
});
