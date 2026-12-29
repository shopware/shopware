/**
 * @sw-package inventory
 */

import { nextTick } from 'vue';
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

    /**
     * The product detail view rendered before the product loaded and crashed in the media form.
     * @regression
     * @see https://github.com/shopware/shopware/pull/18943
     */
    it('should flag the product as loading before awaiting the measurement units', async () => {
        await wrapper.unmount();
        wrapper = null;

        let resolveSearch;
        Shopware.Service('userConfigService').search.mockReturnValue(
            new Promise((resolve) => {
                resolveSearch = resolve;
            }),
        );

        Shopware.Store.get('swProductDetail').$reset();
        expect(Shopware.Store.get('swProductDetail').loading.product).toBe(false);

        wrapper = await createWrapper();

        expect(Shopware.Store.get('swProductDetail').loading.product).toBe(true);

        resolveSearch({ data: {} });
        await flushPromises();
    });

    it('should not keep the product loading when the measurement units cannot be loaded', async () => {
        await wrapper.unmount();
        wrapper = null;

        Shopware.Service('userConfigService').search.mockImplementation((keys) => {
            if (keys.includes('measurement.preferenceUnits')) {
                return Promise.reject(new Error('Request failed'));
            }

            return Promise.resolve({ data: {} });
        });

        Shopware.Store.get('swProductDetail').$reset();

        wrapper = await createWrapper();
        await flushPromises();

        expect(Shopware.Store.get('swProductDetail').loading.product).toBe(false);
    });

    /** @characterization */
    it('loads the sales channels of the product with their domains and languages for Open in Storefront', async () => {
        await wrapper.unmount();
        const loadProduct = jest.fn(() => Promise.resolve({ variation: [] }));

        wrapper = await createWrapper(undefined, loadProduct);
        await flushPromises();

        const [, , criteria] = loadProduct.mock.calls[0];
        const salesChannelCriteria = criteria.getAssociation('visibilities').getAssociation('salesChannel');
        expect(salesChannelCriteria.getAssociation('domains').hasAssociation('language')).toBe(true);
    });

    /**
     * A removed product's detail page still opened instead of redirecting to the product list.
     * @regression
     * @see https://github.com/shopware/shopware/issues/14786
     */
    it('should redirect to product listing when product no longer exists', async () => {
        await wrapper.unmount();

        wrapper = await createWrapper(
            () => Promise.resolve([]),
            () => Promise.resolve(null),
        );

        await wrapper.setProps({
            productId: 'missing-product-id',
        });
        await flushPromises();

        wrapper.vm.createNotificationError = jest.fn();
        wrapper.vm.$router.push.mockClear();

        Shopware.Store.get('swProductDetail').product = {
            id: 'stale-product-id',
            parentId: 'stale-parent-id',
        };
        Shopware.Store.get('swProductDetail').parentProduct = {
            id: 'stale-parent-id',
        };

        await wrapper.vm.loadProduct();
        await nextTick();

        expect(wrapper.vm.createNotificationError).toHaveBeenCalledWith({
            message: 'sw-product.detail.messageProductNotFound',
        });
        expect(wrapper.vm.$router.push).toHaveBeenCalledWith({
            name: 'sw.product.index',
        });
        expect(Shopware.Store.get('swProductDetail').product).toEqual({});
        expect(Shopware.Store.get('swProductDetail').parentProduct).toEqual({});
        expect(wrapper.find('.sw-card-view').exists()).toBe(false);
    });

    /**
     * The new product page showed the previously viewed variant's data.
     * @regression
     * @see https://github.com/shopware/shopware/pull/15396
     */
    it('should clear stale variant data when opening create page after viewing a variant product', async () => {
        await wrapper.unmount();

        const store = Shopware.Store.get('swProductDetail');
        store.product = {
            id: 'variant-123',
            parentId: 'parent-456',
            variation: [],
        };
        store.parentProduct = { id: 'parent-456', name: 'Parent Product' };

        wrapper = await createWrapper(
            () => Promise.resolve([]),
            () => Promise.resolve({ variation: [] }),
            null,
        );

        await flushPromises();
        expect(store.parentProduct).toEqual({});
    });
});
