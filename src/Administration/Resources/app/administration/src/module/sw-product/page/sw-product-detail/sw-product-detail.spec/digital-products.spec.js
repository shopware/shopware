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

    it('requires a download for digital products when external download management is off', async () => {
        Shopware.Store.get('swProductDetail').product = { type: 'digital' };
        Shopware.Store.get('swProductDetail').parentProduct = {};
        Shopware.Store.get('swProductDetail').isDownloadExternallyManaged = false;

        const errors = wrapper.vm.customValidate([], { downloads: [] });

        expect(errors).toHaveLength(1);
        expect(errors[0]).toMatchObject({
            code: 'SW_PRODUCT_DOWNLOADS_EXTERNAL_MANAGEMENT_REQUIRED',
            source: { pointer: '/0/downloads' },
            detail: 'sw-product.detailBase.downloadsExternalManagementRequired',
        });
    });

    it('allows a digital product without downloads when external download management is on', async () => {
        Shopware.Store.get('swProductDetail').product = { type: 'digital' };
        Shopware.Store.get('swProductDetail').parentProduct = {};
        Shopware.Store.get('swProductDetail').isDownloadExternallyManaged = true;

        const errors = wrapper.vm.customValidate([], { downloads: [] });

        expect(errors).toHaveLength(0);
    });

    it('resets external download management when creating a product', async () => {
        const store = Shopware.Store.get('swProductDetail');
        store.isDownloadExternallyManaged = true;

        wrapper.unmount();
        wrapper = await createWrapper(undefined, undefined, null, { routeName: 'sw.product.create.base' });
        await flushPromises();

        expect(store.isDownloadExternallyManaged).toBe(false);
    });

    it.each([
        { downloads: [], expected: true },
        { downloads: [{ id: 'download-id' }], expected: false },
    ])('sets external assignment to $expected when loading an existing product', async ({ downloads, expected }) => {
        const store = Shopware.Store.get('swProductDetail');
        store.isDownloadExternallyManaged = !expected;

        wrapper.unmount();
        wrapper = await createWrapper(undefined, () =>
            Promise.resolve({
                id: 'product-id',
                type: 'digital',
                downloads,
                purchasePrices: [{ currencyId: 'currency-id', gross: 1, net: 1 }],
                variation: [],
            }),
        );
        await flushPromises();

        expect(store.isDownloadExternallyManaged).toBe(expected);
    });

    it('saves a new digital product without downloads when external download management is on', async () => {
        const store = Shopware.Store.get('swProductDetail');
        store.product = {
            isNew: () => true,
            downloads: [],
            prices: [],
            price: [],
        };
        store.creationType = 'digital';
        store.isDownloadExternallyManaged = true;
        wrapper.vm.saveProduct = jest.fn().mockResolvedValue('success');

        await wrapper.vm.onSave();

        expect(wrapper.vm.saveProduct).toHaveBeenCalledTimes(1);
    });
});
