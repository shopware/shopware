/**
 * @sw-package inventory
 */

import { createWrapper, registerCmsPageStoreStub, setupProductDetailPage, silenceBaselinedPageDeprecations } from './setup';

describe('module/sw-product/page/sw-product-detail', () => {
    let wrapper;

    let restoreConsoleError;

    beforeAll(() => {
        restoreConsoleError = silenceBaselinedPageDeprecations();
        registerCmsPageStoreStub();
    });

    beforeEach(async () => {
        wrapper = await setupProductDetailPage();
    });

    afterEach(() => {
        if (wrapper) {
            wrapper.unmount();
        }
    });

    afterAll(() => {
        restoreConsoleError();
    });

    it('should show correct config when there is system config data', async () => {
        await flushPromises();
        await wrapper.unmount();

        wrapper = await createWrapper(
            () => {
                return Promise.resolve([
                    {
                        id: '98432def39fc4624b33213a56b8c944d',
                        name: 'Headless',
                    },
                ]);
            },
            undefined,
            null,
        );

        await flushPromises();
        await flushPromises();
        expect(Shopware.Store.get('swProductDetail').product.visibilities).toHaveLength(1);
    });

    /**
     * New products only received the first 25 default sales channels.
     * @regression
     * @see https://github.com/shopware/shopware/pull/22254
     */
    it('should request every default sales channel by id', async () => {
        await flushPromises();
        await wrapper.unmount();

        const searchedCriteria = [];

        wrapper = await createWrapper(
            (criteria) => {
                searchedCriteria.push(criteria);

                return Promise.resolve([
                    {
                        id: '98432def39fc4624b33213a56b8c944d',
                        name: 'Headless',
                    },
                ]);
            },
            undefined,
            null,
        );

        await flushPromises();
        await flushPromises();

        const salesChannelCriteria = searchedCriteria.find((criteria) =>
            criteria.ids.includes('98432def39fc4624b33213a56b8c944d'),
        );

        expect(salesChannelCriteria).toBeDefined();
        expect(salesChannelCriteria.limit).toBeNull();
    });
});
