/**
 * @sw-package inventory
 */
import { shallowMount } from '@vue/test-utils';
import type { Extension } from 'src/app/store/extensions.store';
import 'src/module/sw-product/page/sw-product-detail/store';

const { Criteria } = Shopware.Data;

type Variants = Array<{ id: string; stock: number }> & { total: number };

const copilot: Extension = { name: 'Copilot', baseUrl: 'https://app.example', permissions: {}, type: 'app' };

// Shows the stock of the rows the grid gets, and whether it shows its loader.
const dataGrid = {
    props: ['dataSource', 'isLoading'],
    template: '<table :aria-busy="isLoading"><td v-for="variant in dataSource">{{ variant.stock }}</td></table>',
};

function variants(stock: number): Variants {
    return Object.assign([{ id: 'variant-id', stock }], { total: 100 });
}

// The product search, which finds the variant with a stock of 5 unless a test says otherwise.
function variantSearch() {
    return jest.fn<Promise<Variants>, [InstanceType<typeof Criteria>]>(() => Promise.resolve(variants(5)));
}

// The query of the product detail route: the overview loads its variants on creation with it.
async function createWrapper(
    search: jest.Mock,
    query: Record<string, string> = { page: '1', limit: '25' },
    productType = 'all',
) {
    const wrapper = shallowMount(await wrapTestComponent('sw-product-variants-overview', { sync: true }), {
        props: {
            productEntity: { id: 'product-id' },
            selectedGroups: [],
            productType,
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

    afterEach(() => {
        jest.restoreAllMocks();
    });

    /** @characterization */
    it('should show the new stock of a variant after a product change', async () => {
        const search = variantSearch();
        const wrapper = await createWrapper(search);
        search.mockResolvedValueOnce(variants(3));

        await publishVariantChange();

        expect(wrapper.get('table').text()).toBe('3');
    });

    /** @characterization */
    it('should keep showing the variants without a loader while they reload after a product change', async () => {
        const search = variantSearch();
        const wrapper = await createWrapper(search);
        search.mockReturnValueOnce(new Promise(() => {}));

        await publishVariantChange();

        expect(wrapper.get('table').attributes('aria-busy')).toBe('false');
    });

    /** @characterization */
    it('should keep the page and filters of the variants when they reload after a product change', async () => {
        const search = variantSearch();
        const wrapper = await createWrapper(search, { page: '2', limit: '10', term: 'red' }, 'digital');
        await wrapper.setData({ includeOptions: [{ id: 'red-id', groupId: 'color-id' }] });
        search.mockClear();

        await publishVariantChange();

        const criteria = search.mock.lastCall?.[0].parse();
        expect(criteria).toEqual(expect.objectContaining({ page: 2, limit: 10 }));
        expect(criteria?.filter).toEqual(
            expect.arrayContaining([
                Criteria.equals('type', 'digital'),
                Criteria.equalsAny('product.optionIds', ['red-id']),
            ]),
        );
        expect(criteria?.query).toContainEqual({ score: 5000, query: Criteria.contains('product.productNumber', 'red') });
    });

    /** @characterization */
    it('should stop reloading the variants after leaving product detail', async () => {
        const search = variantSearch();
        const wrapper = await createWrapper(search);
        wrapper.unmount();
        search.mockClear();

        await publishVariantChange();

        expect(search).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('should keep showing the variants when their reload after a product change fails', async () => {
        jest.spyOn(console, 'error').mockImplementation();
        const search = variantSearch();
        const wrapper = await createWrapper(search);
        search.mockRejectedValueOnce(new Error('search failed'));

        await publishVariantChange();

        expect(wrapper.get('table').text()).toBe('5');
    });
});
