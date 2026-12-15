/**
 * @sw-package inventory
 */
import { toRef, watch } from 'vue';
import 'src/module/sw-settings-seo/component/sw-seo-url/store';
import { openProductDetail, productChange, productDetailStore, publish, serverProduct } from './fixtures';

function notifications(): unknown[] {
    return Object.values(Shopware.Store.get('notification').growlNotifications);
}

describe('module/sw-product/page/sw-product-detail entity changes', () => {
    beforeAll(() => {
        // The product is opened by the test, so only changes load it.
        Shopware.Component.override('sw-product-detail', { methods: { createdComponent() {} } });
    });

    beforeEach(() => {
        productDetailStore().$reset();
        Shopware.Store.get('swSeoUrl').$reset();
        Shopware.Store.get('notification').clearGrowlNotificationsForCurrentUser();
    });

    /** @characterization */
    it('should show the product as the server has it after an app changed it', async () => {
        await openProductDetail();
        serverProduct('Shirt by Copilot');

        await publish(productChange);

        expect(productDetailStore().product.name).toBe('Shirt by Copilot');
    });

    it('should show the changed product while the SEO URLs of the page are not loaded', async () => {
        const stores = Shopware.Store.list().filter((id) => id !== 'swSeoUrl');
        jest.spyOn(Shopware.Store, 'list').mockReturnValue(stores);
        await openProductDetail();
        serverProduct('Shirt by Copilot');

        await publish(productChange);

        expect(productDetailStore().product.name).toBe('Shirt by Copilot');
    });

    /** @characterization */
    it('should show the page loader while the changed product reloads', async () => {
        await openProductDetail();
        const loaderStates: boolean[] = [];
        watch(toRef(productDetailStore(), 'isLoading'), (isLoading) => loaderStates.push(isLoading), { flush: 'sync' });

        await publish(productChange);

        expect(loaderStates).toEqual([true, false]);
    });

    /** @characterization */
    it.each(['upsert', 'delete'] as const)('should keep the product on a %s of one of its variants', async (operation) => {
        await openProductDetail();
        serverProduct('Shirt by Copilot');

        await publish({ ...productChange, ids: ['variant-id'], operation });

        expect(productDetailStore().product.name).toBe('Shirt');
        expect(notifications()).toEqual([]);
    });

    /** @characterization */
    it('should show the changed product only once the running save is done', async () => {
        await openProductDetail();
        productDetailStore().setLoading(['product', true]);
        serverProduct('Shirt by Copilot');

        await publish(productChange);
        expect(productDetailStore().product.name).toBe('Shirt');

        productDetailStore().setLoading(['product', false]);
        await flushPromises();
        expect(productDetailStore().product.name).toBe('Shirt by Copilot');
    });

    /** @characterization */
    it('should show the changed product while other product data, such as its variants, loads', async () => {
        await openProductDetail();
        productDetailStore().setLoading(['variants', true]);
        serverProduct('Shirt by Copilot');

        await publish(productChange);

        expect(productDetailStore().product.name).toBe('Shirt by Copilot');
    });

    /** @characterization */
    it.each([
        ['edited the product', 'My shirt', () => (productDetailStore().product.name = 'My shirt')],
        [
            'changed variant documents',
            'Shirt',
            () =>
                (productDetailStore().documentVariantOperations = {
                    'media-id': { mediaId: 'media-id', title: null, type: 'remove' },
                }),
        ],
        [
            'edited an SEO URL',
            'Shirt',
            () => {
                const seoUrl = { foreignKey: 'product-id', seoPathInfo: 'my-shirt' };
                Shopware.Store.get('swSeoUrl').seoUrlCollection = [seoUrl] as unknown as EntityCollection<'seo_url'>;
            },
        ],
    ])('should offer a reload instead of reloading when the merchant %s', async (_, shownName, edit) => {
        await openProductDetail();
        edit();
        serverProduct('Shirt by Copilot');

        await publish(productChange);

        expect(productDetailStore().product.name).toBe(shownName);
        expect(notifications()).toEqual([expect.objectContaining({ title: 'global.entity-change.titleChangedByAnApp' })]);
    });

    /** @characterization */
    it('should open the product listing and say so when an app deleted the product', async () => {
        const { router } = await openProductDetail();

        await publish({ ...productChange, operation: 'delete' });

        expect(router.currentRoute.value.name).toBe('sw.product.index');
        expect(notifications()).toEqual([expect.objectContaining({ title: 'global.entity-change.titleDeletedByAnApp' })]);
    });

    /** @characterization */
    it('should say only once that an app deleted the product while its change waited for a save', async () => {
        await openProductDetail();
        productDetailStore().setLoading(['product', true]);
        await publish(productChange);
        await publish({ ...productChange, operation: 'delete' });
        serverProduct();

        productDetailStore().setLoading(['product', false]);
        await flushPromises();

        expect(notifications()).toEqual([expect.objectContaining({ title: 'global.entity-change.titleDeletedByAnApp' })]);
    });

    /** @characterization */
    it('should open the product listing and say so when the changed product is gone', async () => {
        const { router } = await openProductDetail();
        serverProduct();

        await publish(productChange);

        expect(router.currentRoute.value.name).toBe('sw.product.index');
        expect(notifications()).toEqual([expect.objectContaining({ message: 'sw-product.detail.messageProductNotFound' })]);
    });
});
