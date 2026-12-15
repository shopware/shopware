/**
 * @sw-package framework
 */
import { createListingLoads } from './listing-load.helper';

describe('src/app/helper/listing-load.helper', () => {
    /** @characterization */
    it('lets the latest load write its rows and end the loading state, even a silent one', () => {
        const page = { isLoading: false };
        const loads = createListingLoads(page);
        const merchantLoad = loads.start({ silent: false });
        const reload = loads.start({ silent: true });
        merchantLoad.end();

        expect(reload.end()).toBe(true);
        expect(page.isLoading).toBe(false);
    });
});
