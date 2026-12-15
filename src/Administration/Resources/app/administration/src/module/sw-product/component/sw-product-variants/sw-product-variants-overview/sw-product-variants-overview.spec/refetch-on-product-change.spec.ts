/**
 * @sw-package inventory
 */
import { shallowMount } from '@vue/test-utils';
import type { Extension } from 'src/app/store/extensions.store';
import 'src/module/sw-product/page/sw-product-detail/store';

const { Criteria } = Shopware.Data;
const copilot = { name: 'Copilot', baseUrl: 'https://app.example', permissions: {}, type: 'app' } as Extension;
const variantChange = [{ entity: 'product', ids: ['variant-id'], operation: 'upsert' as const }];
const variants = (stock: number) => Object.assign([{ id: 'variant-id', stock }], { total: 100 });

// Opens the variants on a product detail route; the product search finds the variant with a stock of 5.
async function openVariants(query: Record<string, string> = { page: '1', limit: '25' }, productType = 'all') {
    const search = jest.fn<Promise<ReturnType<typeof variants>>, [InstanceType<typeof Criteria>]>();
    search.mockResolvedValue(variants(5));
    const wrapper = shallowMount(await wrapTestComponent('sw-product-variants-overview', { sync: true }), {
        props: { productEntity: { id: 'product-id' }, selectedGroups: [], productType },
        global: {
            mocks: { $route: { query } },
            stubs: {
                // Shows the stock of the rows it gets, and whether it shows its loader.
                'sw-data-grid': {
                    props: ['dataSource', 'isLoading'],
                    template: '<table :aria-busy="isLoading"><td v-for="row in dataSource">{{ row.stock }}</td></table>',
                },
            },
            provide: {
                repositoryFactory: { create: () => ({ search }) },
                mediaService: { getDefaultFolderId: () => Promise.resolve('folder-id') },
                searchRankingService: {},
            },
        },
    });
    await flushPromises();

    return { wrapper, search };
}

async function publishVariantChange(): Promise<void> {
    Shopware.Service('entityChangeService').publish(variantChange, copilot);
    await flushPromises();
}

describe('src/module/sw-product/component/sw-product-variants/sw-product-variants-overview refetch on product change', () => {
    beforeEach(() => {
        const store = Shopware.Store.get('swProductDetail');
        store.$reset();
        store.product = { id: 'product-id', parentId: null } as unknown as typeof store.product;
    });

    /** @characterization */
    it('should show the new stock of a variant after a product change', async () => {
        const { wrapper, search } = await openVariants();
        search.mockResolvedValueOnce(variants(3));
        await publishVariantChange();

        expect(wrapper.get('table').text()).toBe('3');
    });

    /** @characterization */
    it('should keep showing the variants without a loader while they reload after a product change', async () => {
        const { wrapper, search } = await openVariants();
        search.mockReturnValueOnce(new Promise(() => {}));
        await publishVariantChange();

        expect(wrapper.get('table').attributes('aria-busy')).toBe('false');
    });

    /** @characterization */
    it('should keep the page and filters of the variants when they reload after a product change', async () => {
        const { wrapper, search } = await openVariants({ page: '2', limit: '10', term: 'red' }, 'digital');
        await wrapper.setData({ includeOptions: [{ id: 'red-id', groupId: 'color-id' }] });
        await publishVariantChange();

        const criteria = search.mock.lastCall?.[0].parse();
        expect(criteria).toEqual(expect.objectContaining({ page: 2, limit: 10 }));
        expect(criteria?.filter).toContainEqual(Criteria.equalsAny('product.optionIds', ['red-id']));
        expect(criteria?.filter).toContainEqual(Criteria.equals('type', 'digital'));
        expect(criteria?.query).toContainEqual({ score: 5000, query: Criteria.contains('product.productNumber', 'red') });
    });

    /** @characterization */
    it('should stop reloading the variants after leaving product detail', async () => {
        const { wrapper, search } = await openVariants();
        wrapper.unmount();
        search.mockClear();
        await publishVariantChange();

        expect(search).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('should keep showing the variants when their reload after a product change fails', async () => {
        // Only silences the logged failure; any other console error still fails the test.
        jest.spyOn(console, 'error').mockImplementationOnce(() => {});
        const { wrapper, search } = await openVariants();
        search.mockRejectedValueOnce(new Error('search failed'));
        await publishVariantChange();

        expect(wrapper.get('table').text()).toBe('5');
    });
});
