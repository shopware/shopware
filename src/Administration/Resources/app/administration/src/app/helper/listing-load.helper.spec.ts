/**
 * @sw-package framework
 */
import { createListingLoads } from './listing-load.helper';

describe('src/app/helper/listing-load.helper', () => {
    /** @characterization */
    it('lets the latest load write its rows and end the loading state, even a silent one', async () => {
        const page = { isLoading: false };
        const loads = createListingLoads(page);
        const merchantLoad = loads.start({ silent: false });
        const reload = loads.start({ silent: true });
        await merchantLoad.end();

        expect(await reload.end()).toBe(true);
        expect(page.isLoading).toBe(false);
    });

    /** @characterization */
    it('lets the newest load still running write its rows when the latest load fails', async () => {
        const page = { isLoading: false };
        const loads = createListingLoads(page);
        const earlierLoad = loads.start({ silent: false });
        const runningLoad = loads.start({ silent: false });
        const failedLoad = loads.start({ silent: true });
        earlierLoad.fail();
        failedLoad.fail();

        expect([page.isLoading, await runningLoad.end()]).toEqual([true, true]);
    });

    /** @characterization */
    it('lets no earlier load write its rows when a load fails after rows were written', async () => {
        const page = { isLoading: false };
        const loads = createListingLoads(page);
        const earlierLoad = loads.start({ silent: false });
        await loads.start({ silent: false }).end();
        loads.start({ silent: true }).fail();

        expect([page.isLoading, await earlierLoad.end()]).toEqual([false, false]);
    });
});
