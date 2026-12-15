/**
 * @sw-package inventory
 */
import { shallowMount } from '@vue/test-utils';
import type { Extension } from 'src/app/store/extensions.store';
import 'src/module/sw-product/page/sw-product-detail/store';

const copilot: Extension = { name: 'Copilot', baseUrl: 'https://app.example', permissions: {}, type: 'app' };

// Shows the stock of the rows the grid gets, and whether it shows its loader.
const dataGrid = {
    props: ['dataSource', 'isLoading'],
    template: '<table :aria-busy="isLoading"><td v-for="variant in dataSource">{{ variant.stock }}</td></table>',
};

function variants(stock: number) {
    return Object.assign([{ id: 'variant-id', stock }], { total: 100 });
}

// The query of the product detail route: the overview loads its variants on creation with it.
async function createWrapper(search: jest.Mock, query: Record<string, string> = { page: '1', limit: '25' }) {
    const wrapper = shallowMount(await wrapTestComponent('sw-product-variants-overview', { sync: true }), {
        props: {
            productEntity: { id: 'product-id' },
            selectedGroups: [],
        },
        global: {
            mocks: { $route: { query } },
            stubs: { 'sw-data-grid': dataGrid },
            provide: {
                repositoryFactory: {
                    create: () => ({ search }),
                },
                mediaService: {
                    getDefaultFolderId: () => Promise.resolve('folder-id'),
                },
                searchRankingService: {},
            },
        },
    });
    await flushPromises();

    return wrapper;
}

async function publishVariantChange(): Promise<void> {
    Shopware.Service('entityChangeService').publish(
        [{ entity: 'product', ids: ['variant-id'], operation: 'upsert' }],
        copilot,
    );
    await flushPromises();
}

describe('src/module/sw-product/component/sw-product-variants/sw-product-variants-overview refetch on product change', () => {
    beforeEach(() => {
        const store = Shopware.Store.get('swProductDetail');
        store.$reset();
        store.product = { id: 'product-id', parentId: null } as unknown as typeof store.product;
    });

    /** @behavior */
    it('should show the new stock of a variant after a product change', async () => {
        const search = jest.fn(() => Promise.resolve(variants(5)));
        const wrapper = await createWrapper(search);
        search.mockResolvedValueOnce(variants(3));

        await publishVariantChange();

        expect(wrapper.get('table').text()).toBe('3');
    });

    /** @behavior */
    it('should keep showing the variants without a loader while they reload after a product change', async () => {
        const search = jest.fn(() => Promise.resolve(variants(5)));
        const wrapper = await createWrapper(search);
        search.mockReturnValueOnce(new Promise(() => {}));

        await publishVariantChange();

        expect(wrapper.get('table').attributes('aria-busy')).toBe('false');
    });
});
