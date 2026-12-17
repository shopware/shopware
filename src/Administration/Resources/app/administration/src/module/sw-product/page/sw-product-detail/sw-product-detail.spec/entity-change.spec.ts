/**
 * @sw-package inventory
 */
import { config, shallowMount } from '@vue/test-utils';
import { toRef, watch } from 'vue';
import { createMemoryHistory, createRouter, type Router } from 'vue-router';
import type { EntityChange } from 'src/app/service/entity-change.service';
import 'src/module/sw-settings-seo/component/sw-seo-url/store';
import { copilot } from 'src/module/sw-product/component/sw-product-variants/sw-product-variants-overview/sw-product-variants-overview.spec/fixtures';

// The page uses the router of the test, not the $route and $router mocks of the Jest setup.
delete config.global.mocks.$route;
delete config.global.mocks.$router;

const productChange: EntityChange = { entity: 'product', ids: ['product-id'], operation: 'upsert' };
type Responses = { addResponse(response: { method: string; url: string; response: object }): void };
const { responses } = (global as unknown as { repositoryFactoryMock: { responses: Responses } }).repositoryFactoryMock;

// The product the server returns from now on, with the fields its loader and change check read.
// Without a name, the product is gone.
function serverProduct(name?: string): void {
    const purchasePrices = [{ currencyId: 'currency-id', net: 1, gross: 1, linked: true }];
    const data = name
        ? [{ id: 'product-id', type: 'product', attributes: { name, purchasePrices, extensions: {} }, relationships: {} }]
        : [];
    responses.addResponse({ method: 'POST', url: '/search/product', response: { data, meta: { total: data.length } } });
}

function productDetailStore() {
    return Shopware.Store.get('swProductDetail');
}

function notifications(): unknown[] {
    return Object.values(Shopware.Store.get('notification').growlNotifications);
}

// Opens the detail page of the product the server has as "Shirt", and returns its router.
async function openProductDetail(): Promise<Router> {
    serverProduct('Shirt');
    const product = await Shopware.Service('repositoryFactory')
        .create('product')
        .get('product-id' as EntityKey<'product'>);
    productDetailStore().product = product as ReturnType<typeof productDetailStore>['product'];

    const router = createRouter({
        history: createMemoryHistory(),
        routes: ['sw.product.index', 'sw.product.detail'].map((name) => ({ name, path: `/${name}`, component: {} })),
    });
    await router.push({ name: 'sw.product.detail' });

    shallowMount(await wrapTestComponent('sw-product-detail', { sync: true }), {
        props: { productId: 'product-id' },
        global: {
            plugins: [router],
            provide: {
                mediaService: {},
                numberRangeService: {},
                seoUrlService: {},
                systemConfigApiService: {},
                entityValidationService: {},
            },
        },
    });
    await flushPromises();

    return router;
}

async function publish(change: EntityChange): Promise<void> {
    Shopware.Service('entityChangeService').publish([change], copilot);
    await flushPromises();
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
        const router = await openProductDetail();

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
        const router = await openProductDetail();
        serverProduct();

        await publish(productChange);

        expect(router.currentRoute.value.name).toBe('sw.product.index');
        expect(notifications()).toEqual([expect.objectContaining({ message: 'sw-product.detail.messageProductNotFound' })]);
    });
});
