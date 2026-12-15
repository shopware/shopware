/**
 * @sw-package inventory
 */
import { shallowMount, type VueWrapper } from '@vue/test-utils';
import type { ComponentPublicInstance } from 'vue';
import type { EntityChange } from 'src/app/service/entity-change.service';
import Criteria from 'src/core/data/criteria.data';

type Product = { id: string; name: string };
type ProductSearchResult = Product[] & { total: number };

const productSearch = jest.fn<Promise<ProductSearchResult>, [{ page: number; limit: number }]>();
const router = {
    replace: jest.fn<void, [{ query: object }]>(),
    push: jest.fn(),
    resolve: () => ({ fullPath: '/sw/product/index' }),
    currentRoute: { value: { query: {} } },
};

function searchResult(...names: string[]): ProductSearchResult {
    return Object.assign(
        names.map((name) => ({ id: `${name}-id`, name })),
        { total: names.length },
    );
}

// Returns the function that lets the held search finish with its result.
function holdNextSearch(): (result: ProductSearchResult) => Promise<void> {
    let finish: (result: ProductSearchResult) => void = () => {};
    productSearch.mockImplementationOnce(
        () =>
            new Promise((resolve) => {
                finish = resolve;
            }),
    );

    return async (result) => {
        finish(result);
        await flushPromises();
    };
}

async function createWrapper(query = {}) {
    return shallowMount(await wrapTestComponent('sw-product-list', { sync: true }), {
        global: {
            stubs: {
                'sw-page': { template: '<div><slot name="content" /><slot name="sidebar" /></div>' },
                'sw-sidebar': { template: '<div><slot /></div>' },
                'sw-sidebar-item': { emits: ['click'], template: '<button @click="$emit(\'click\')" />' },
                'sw-entity-listing': await wrapTestComponent('sw-entity-listing', { sync: true }),
                'sw-sidebar-filter-panel': {
                    name: 'sw-sidebar-filter-panel',
                    emits: ['criteria-changed'],
                    template: '<div />',
                },
            },
            mocks: { $router: router, $route: { name: 'sw.product.index', query, meta: { $module: {} } } },
            provide: {
                repositoryFactory: {
                    create: (entity: string) => ({
                        search: entity === 'product' ? productSearch : () => Promise.resolve([]),
                    }),
                },
                numberRangeService: {},
                searchRankingService: { isValidTerm: () => false },
                filterFactory: { create: () => [] },
                acl: { can: () => true },
            },
        },
    });
}

describe('module/sw-product/page/sw-product-list load', () => {
    let wrapper: VueWrapper;

    const grid = () =>
        wrapper.findComponent('.sw-product-list-grid') as unknown as VueWrapper<
            ComponentPublicInstance<{ isLoading: boolean; dataSource: Product[] }>
        >;

    const rowNames = () =>
        grid()
            .props('dataSource')
            .map((product) => product.name);

    async function refresh(): Promise<void> {
        await wrapper.get('[title="sw-product.list.titleSidebarItemRefresh"]').trigger('click');
        await flushPromises();
    }

    async function selectProduct(product: Product): Promise<void> {
        grid().vm.$emit('selection-change', { [product.id]: product });
        await flushPromises();
    }

    beforeAll(() => {
        // eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- registers a test double, not a feature
        Shopware.Service().register('filterService', () => ({
            mergeWithStoredFilters: (storeKey: string, criteria: unknown) => criteria,
        }));
    });

    async function publish(change: EntityChange): Promise<void> {
        Shopware.Service('entityChangeService').publish([change], {
            name: 'Copilot',
            baseUrl: 'https://app.example',
            permissions: {},
            type: 'app',
        });
        await flushPromises();
    }

    async function goToPage(page: number, limit: number): Promise<void> {
        grid().vm.$emit('page-change', { page, limit });
        await flushPromises();
    }

    beforeEach(async () => {
        productSearch.mockReset();
        router.replace.mockReset();
        Shopware.Store.get('shopwareApps').selectedIds = [];

        productSearch.mockResolvedValueOnce(searchResult('shirt', 'shoe'));
        wrapper = await createWrapper();
        await refresh();
    });

    /** @characterization */
    it('shows the loading state while a normal load runs', async () => {
        holdNextSearch();

        await refresh();

        expect(grid().props('isLoading')).toBe(true);
    });

    /** @characterization */
    it('clears the selection when a normal load finishes', async () => {
        await selectProduct({ id: 'shirt-id', name: 'shirt' });
        productSearch.mockResolvedValueOnce(searchResult('shirt', 'shoe'));

        await refresh();

        expect(Shopware.Store.get('shopwareApps').selectedIds).toEqual([]);
    });

    const productChange: EntityChange = { entity: 'product', ids: ['shoe-id'], operation: 'upsert' };

    describe('when an app reports changes', () => {
        /** @characterization */
        it('reloads the products with the current filters, search term, sorting and page', async () => {
            productSearch.mockResolvedValue(Object.assign(searchResult('shirt'), { total: 30 }));
            wrapper.unmount();
            wrapper = await createWrapper({ term: 'shirt', sortBy: 'stock', sortDirection: 'ASC' });
            const activeFilter = Criteria.equals('active', true);
            const filterPanel = wrapper.findComponent({ name: 'sw-sidebar-filter-panel' }) as VueWrapper;
            filterPanel.vm.$emit('criteria-changed', [activeFilter]);
            await goToPage(2, 10);
            productSearch.mockClear();

            await publish(productChange);

            expect(productSearch.mock.lastCall?.[0]).toMatchObject({
                page: 2,
                limit: 10,
                term: 'shirt',
                sortings: expect.arrayContaining([expect.objectContaining({ field: 'stock', order: 'ASC' })]) as unknown,
                filters: expect.arrayContaining([activeFilter]) as unknown,
            });
        });

        /** @characterization */
        it('keeps the rows mounted while it reloads, so the grid keeps its scroll position', async () => {
            const firstRow = wrapper.get('.sw-data-grid__body tr').element;
            productSearch.mockResolvedValueOnce(searchResult('shirt', 'socks'));

            await publish(productChange);

            expect(wrapper.get('.sw-data-grid__body tr').element).toBe(firstRow);
        });

        /** @characterization */
        it('keeps the selected rows that still exist', async () => {
            await selectProduct({ id: 'shirt-id', name: 'shirt' });
            productSearch.mockResolvedValueOnce(searchResult('shirt', 'socks'));

            await publish(productChange);

            expect(Shopware.Store.get('shopwareApps').selectedIds).toEqual(['shirt-id']);
        });

        /** @characterization */
        it('goes back one page when deletions empty the current page', async () => {
            await goToPage(2, 10);
            productSearch.mockResolvedValueOnce(Object.assign(searchResult(), { total: 10 }));

            await publish({ entity: 'product', ids: ['shoe-id'], operation: 'delete' });

            expect(router.replace.mock.lastCall?.[0]).toMatchObject({ query: { page: 1, limit: 10 } });
        });

        /** @characterization */
        it('ignores changes to other entity types', async () => {
            productSearch.mockClear();

            await publish({ entity: 'category', ids: ['category-id'], operation: 'upsert' });

            expect(productSearch).not.toHaveBeenCalled();
        });
    });

    describe('when a reload overlaps a load the merchant started', () => {
        /** @characterization */
        it('keeps the rows of the later load when the earlier reload finishes last', async () => {
            const finishReload = holdNextSearch();
            await publish(productChange);
            productSearch.mockResolvedValueOnce(searchResult('socks'));
            await refresh();

            await finishReload(searchResult('shirt', 'shoe'));

            expect(rowNames()).toEqual(['socks']);
        });

        /** @characterization */
        it('keeps the loading state of the later load when the earlier reload finishes first', async () => {
            const finishReload = holdNextSearch();
            await publish(productChange);
            holdNextSearch();
            await refresh();

            await finishReload(searchResult('shirt', 'shoe'));

            expect(grid().props('isLoading')).toBe(true);
        });
    });
});
