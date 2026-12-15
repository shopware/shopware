/**
 * @sw-package inventory
 */
import { shallowMount } from '@vue/test-utils';
import type { Extension } from 'src/app/store/extensions.store';
import 'src/module/sw-product/page/sw-product-detail/store';

/** @private */
export const copilot = { name: 'Copilot', baseUrl: 'https://copilot.example', permissions: {}, type: 'app' } as Extension;

// Product detail shows the parent product, without state from earlier tests.
/** @private */
export function openParentProduct(): void {
    const store = Shopware.Store.get('swProductDetail');
    store.$reset();
    store.product = { id: 'product-id', parentId: null } as unknown as typeof store.product;
}

// Mounts the variants overview on a product detail route. Unless `stubs` replace it, the grid shows the stock of
// its rows and, in `aria-busy`, whether it shows its loader.
/** @private */
export async function mountVariantsOverview(
    repository: Record<string, jest.Mock>,
    { query = { page: '1', limit: '25' } as Record<string, string>, productType = 'all', stubs = {} } = {},
) {
    const wrapper = shallowMount(await wrapTestComponent('sw-product-variants-overview', { sync: true }), {
        props: { productEntity: { id: 'product-id' }, selectedGroups: [], productType },
        global: {
            mocks: { $route: { query } },
            stubs: {
                'sw-data-grid': {
                    props: ['dataSource', 'isLoading'],
                    template: '<table :aria-busy="isLoading"><td v-for="row in dataSource">{{ row.stock }}</td></table>',
                },
                ...stubs,
            },
            provide: {
                repositoryFactory: { create: () => repository },
                mediaService: { getDefaultFolderId: () => Promise.resolve('folder-id') },
                searchRankingService: {},
            },
        },
    });
    await flushPromises();

    return wrapper;
}
