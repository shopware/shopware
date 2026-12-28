/**
 * @sw-package inventory
 */
import { shallowMount, type VueWrapper } from '@vue/test-utils';
import type { ComponentPublicInstance } from 'vue';
import type { EntityChange } from 'src/app/service/entity-change.service';
import Criteria from 'src/core/data/criteria.data';
import { cloneDeep } from 'src/core/service/utils/object.utils';

type Product = { id: string; name: string };
type ProductSearchResult = Product[] & { total: number };
type Grid = VueWrapper<ComponentPublicInstance<{ isLoading: boolean; dataSource: Product[] }>>;

const productSearch = jest.fn<Promise<ProductSearchResult>, [{ page: number; limit: number }]>();
// Like the filter service, it returns a copy of the criteria.
const mergeWithStoredFilters = jest.fn((storeKey: string, criteria: unknown) => Promise.resolve(cloneDeep(criteria)));
const copilot = { name: 'Copilot', baseUrl: 'https://app.example', permissions: {}, type: 'app' } as const;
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
    productSearch.mockReturnValueOnce(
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
                        entityName: entity,
                        search: entity === 'product' ? productSearch : () => Promise.resolve([]),
                        save: () => Promise.resolve(),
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

    const grid = () => wrapper.findComponent('.sw-product-list-grid') as unknown as Grid;

    const filterPanel = () => wrapper.findComponent({ name: 'sw-sidebar-filter-panel' });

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
        Shopware.Service().register('filterService', () => ({ mergeWithStoredFilters }));
    });

    async function publish(change: EntityChange): Promise<void> {
        Shopware.Service('entityChangeService').publish([change], copilot);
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
    it('clears the selection when a normal load finishes', async () => {
        await selectProduct({ id: 'shirt-id', name: 'shirt' });
        productSearch.mockResolvedValueOnce(searchResult('shirt', 'shoe'));

        await refresh();

        expect(Shopware.Store.get('shopwareApps').selectedIds).toEqual([]);
    });

    /** @characterization */
    it('ends the loading state when a normal load fails', async () => {
        productSearch.mockRejectedValueOnce(new Error('Network Error'));

        await refresh();

        expect(grid().props('isLoading')).toBe(false);
    });

    const productChange: EntityChange = { entity: 'product', ids: ['shoe-id'], operation: 'upsert' };

    describe('when an app reports changes', () => {
        /** @characterization */
        it('reloads the products with the current filters, search term, sorting and page', async () => {
            productSearch.mockResolvedValue(Object.assign(searchResult('shirt'), { total: 30 }));
            wrapper.unmount();
            wrapper = await createWrapper({ term: 'shirt', sortBy: 'stock', sortDirection: 'ASC' });
            const activeFilter = Criteria.equals('active', true);
            (filterPanel() as VueWrapper).vm.$emit('criteria-changed', [activeFilter]);
            await goToPage(2, 10);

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
        it('drops the rows that an app deletes from the selection', async () => {
            const [shirtCheckbox, shoeCheckbox] = wrapper.findAll('.sw-data-grid__body .mt-field__checkbox input');
            await shirtCheckbox.setValue(true);
            await shoeCheckbox.setValue(true);
            productSearch.mockResolvedValueOnce(searchResult('shoe'));

            await publish({ entity: 'product', ids: ['shirt-id'], operation: 'delete' });

            expect(Shopware.Store.get('shopwareApps').selectedIds).toEqual(['shoe-id']);
        });

        /** @characterization */
        it('goes back one page when deletions empty the current page', async () => {
            await goToPage(2, 10);
            productSearch.mockResolvedValueOnce(Object.assign(searchResult(), { total: 10 }));

            await publish({ entity: 'product', ids: ['shoe-id'], operation: 'delete' });

            expect(router.replace.mock.lastCall?.[0]).toMatchObject({ query: { page: 1, limit: 10 } });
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

        /** @characterization */
        it('clears the selection when a normal load finishes after a later reload', async () => {
            await selectProduct({ id: 'shirt-id', name: 'shirt' });
            const finishLoad = holdNextSearch();
            await refresh();
            productSearch.mockResolvedValueOnce(searchResult('shirt', 'socks'));
            await publish(productChange);

            await finishLoad(searchResult('shirt', 'shoe'));

            expect(Shopware.Store.get('shopwareApps').selectedIds).toEqual([]);
        });

        /** @characterization */
        it('lets a normal load write its rows when a later reload fails in its search', async () => {
            const finishLoad = holdNextSearch();
            await refresh();
            productSearch.mockRejectedValueOnce(new Error('Network Error'));
            await publish(productChange);

            await finishLoad(searchResult('shirt', 'socks'));

            expect(rowNames()).toEqual(['shirt', 'socks']);
        });

        /** @characterization */
        it('lets a normal load write its rows when a later reload fails before it searches', async () => {
            const error = new Error('Network Error');
            const logError = jest.spyOn(Shopware.Utils.debug, 'error').mockImplementationOnce(() => {});
            const finishLoad = holdNextSearch();
            await refresh();
            mergeWithStoredFilters.mockRejectedValueOnce(error);
            await publish(productChange);

            await finishLoad(searchResult('shirt', 'socks'));

            expect([rowNames(), grid().props('isLoading'), logError.mock.calls]).toEqual([
                ['shirt', 'socks'],
                false,
                [['Entity change refetch', error]],
            ]);
        });
    });

    /** @characterization */
    it('keeps the rows and the filter count of a later load when an earlier load builds its criteria more slowly', async () => {
        let finishCriteria: () => void = () => {};
        mergeWithStoredFilters.mockImplementationOnce(
            () =>
                new Promise((resolve) => {
                    finishCriteria = () => resolve(new Criteria(1, 25).addFilter(Criteria.equals('active', true)));
                }),
        );
        productSearch.mockResolvedValueOnce(searchResult('socks')).mockResolvedValueOnce(searchResult('shirt'));
        await refresh();
        await refresh();

        finishCriteria();
        await flushPromises();

        expect([rowNames(), filterPanel().attributes('active-filter-number')]).toEqual([['socks'], '0']);
    });

    /** @characterization */
    it('goes back one page after an inline edit when deletions emptied its page', async () => {
        await goToPage(2, 10);
        productSearch.mockResolvedValueOnce(Object.assign(searchResult('shirt'), { total: 11 }));
        await refresh();
        await wrapper.get('.sw-data-grid__cell--name').trigger('dblclick');
        productSearch.mockResolvedValue(Object.assign(searchResult(), { total: 10 }));
        await publish({ entity: 'product', ids: ['shirt-id'], operation: 'delete' });

        await wrapper.get('.sw-data-grid__inline-edit-save').trigger('click');
        await flushPromises();

        expect(router.replace.mock.lastCall?.[0]).toMatchObject({ query: { page: 1, limit: 10 } });
    });

    describe('while a row is in inline edit', () => {
        beforeEach(async () => {
            await wrapper.get('.sw-data-grid__cell--name').trigger('dblclick');
            productSearch.mockResolvedValueOnce(searchResult('shirt', 'socks'));
            await publish(productChange);
        });

        /** @characterization */
        it('keeps the rows when an app reports changes', () => {
            expect(rowNames()).toEqual(['shirt', 'shoe']);
        });

        /** @characterization */
        it('reloads the rows when an app reports changes after the merchant paged away from the edited row', async () => {
            await goToPage(2, 2);
            productSearch.mockResolvedValueOnce(searchResult('hat'));
            await refresh();
            productSearch.mockResolvedValue(searchResult('cap'));

            await publish(productChange);

            expect(rowNames()).toEqual(['cap']);
        });

        /** @characterization */
        it('reloads the rows once the edit is saved', async () => {
            productSearch.mockResolvedValue(searchResult('shirt', 'socks'));

            await wrapper.get('.sw-data-grid__inline-edit-save').trigger('click');
            await flushPromises();

            expect(rowNames()).toEqual(['shirt', 'socks']);
        });

        /** @characterization */
        it('reloads the rows once the edit is cancelled', async () => {
            productSearch.mockResolvedValue(searchResult('shirt', 'socks'));

            await wrapper.get('.sw-data-grid__inline-edit-cancel').trigger('click');
            await flushPromises();

            expect(rowNames()).toEqual(['shirt', 'socks']);
        });

        /** @characterization */
        it('reloads for changes that apps report during the reload after the edit only once it finished', async () => {
            // The grid searches on its own after the save, then the page reloads.
            productSearch.mockResolvedValueOnce(searchResult('shirt', 'socks'));
            const finishReload = holdNextSearch();
            await wrapper.get('.sw-data-grid__inline-edit-save').trigger('click');
            await flushPromises();
            const searches = productSearch.mock.calls.length;
            productSearch.mockResolvedValue(searchResult('shirt'));

            await publish(productChange);
            expect(productSearch).toHaveBeenCalledTimes(searches);

            await finishReload(searchResult('shirt', 'socks'));
            expect(productSearch).toHaveBeenCalledTimes(searches + 1);
        });
    });
});
