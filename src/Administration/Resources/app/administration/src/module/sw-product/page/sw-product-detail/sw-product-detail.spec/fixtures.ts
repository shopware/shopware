/**
 * @sw-package inventory
 */
import { config, shallowMount, type VueWrapper } from '@vue/test-utils';
import { createMemoryHistory, createRouter, type Router } from 'vue-router';
import type { EntityChange } from 'src/app/service/entity-change.service';
import type { Extension } from 'src/app/store/extensions.store';

// The page uses the router of the test, not the $route and $router mocks of the Jest setup.
delete config.global.mocks.$route;
delete config.global.mocks.$router;

// The app that reports the changes.
const copilot = { name: 'Copilot', baseUrl: 'https://copilot.example', permissions: {}, type: 'app' } as Extension;

/** @private */
export const productChange: EntityChange = { entity: 'product', ids: ['product-id'], operation: 'upsert' };

type Responses = { addResponse(response: { method: string; url: string; response: object }): void };
const { responses } = (global as unknown as { repositoryFactoryMock: { responses: Responses } }).repositoryFactoryMock;

// The product the server returns from now on, with the fields its loader and change check read.
// Without a name, the product is gone.
/** @private */
export function serverProduct(name?: string): void {
    const purchasePrices = [{ currencyId: 'currency-id', net: 1, gross: 1, linked: true }];
    const data = name
        ? [{ id: 'product-id', type: 'product', attributes: { name, purchasePrices, extensions: {} }, relationships: {} }]
        : [];
    responses.addResponse({ method: 'POST', url: '/search/product', response: { data, meta: { total: data.length } } });
}

/** @private */
export function productDetailStore() {
    return Shopware.Store.get('swProductDetail');
}

// Opens the detail page of the product the server has as "Shirt", and returns the page and its router.
/** @private */
export async function openProductDetail({ stubs = {} } = {}): Promise<{ router: Router; wrapper: VueWrapper }> {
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

    const wrapper = shallowMount(await wrapTestComponent('sw-product-detail', { sync: true }), {
        props: { productId: 'product-id' },
        global: {
            plugins: [router],
            stubs,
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

    return { router, wrapper };
}

/** @private */
export async function publish(change: EntityChange): Promise<void> {
    Shopware.Service('entityChangeService').publish([change], copilot);
    await flushPromises();
}
