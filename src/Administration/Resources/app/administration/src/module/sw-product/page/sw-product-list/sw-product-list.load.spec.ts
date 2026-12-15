/**
 * @sw-package inventory
 */
import { shallowMount, type VueWrapper } from '@vue/test-utils';
import type { ComponentPublicInstance } from 'vue';

type Product = { id: string; name: string };
type ProductSearchResult = Product[] & { total: number };

const productSearch = jest.fn<Promise<ProductSearchResult>, []>();

function searchResult(...names: string[]): ProductSearchResult {
    return Object.assign(
        names.map((name) => ({ id: `${name}-id`, name })),
        { total: names.length },
    );
}

function holdNextSearch(): void {
    productSearch.mockImplementationOnce(() => new Promise(() => {}));
}

async function createWrapper() {
    return shallowMount(await wrapTestComponent('sw-product-list', { sync: true }), {
        global: {
            stubs: {
                'sw-page': { template: '<div><slot name="content" /><slot name="sidebar" /></div>' },
                'sw-sidebar': { template: '<div><slot /></div>' },
                'sw-sidebar-item': { emits: ['click'], template: '<button @click="$emit(\'click\')" />' },
                'sw-entity-listing': {
                    name: 'sw-entity-listing',
                    props: ['isLoading', 'dataSource'],
                    emits: ['selection-change'],
                    template: '<div />',
                },
            },
            mocks: { $route: { name: 'sw.product.index', query: {}, meta: { $module: {} } } },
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
        wrapper.findComponent({ name: 'sw-entity-listing' }) as unknown as VueWrapper<
            ComponentPublicInstance<{ isLoading: boolean; dataSource: Product[] }>
        >;

    async function refresh(): Promise<void> {
        await wrapper.get('[title="sw-product.list.titleSidebarItemRefresh"]').trigger('click');
        await flushPromises();
    }

    async function loadSilently(): Promise<void> {
        // eslint-disable-next-line sw-test-rules/no-vm-access -- no UI starts a silent load, the entity change hook will call it
        const page = wrapper.vm as unknown as { getList: (options: { silent: boolean }) => Promise<void> };

        await page.getList({ silent: true });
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

    beforeEach(async () => {
        productSearch.mockReset();
        Shopware.Store.get('shopwareApps').selectedIds = [];

        productSearch.mockResolvedValueOnce(searchResult('shirt', 'shoe'));
        wrapper = await createWrapper();
        await refresh();
    });

    afterEach(() => {
        wrapper?.unmount();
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

    /** @characterization */
    it('keeps the grid out of the loading state while a silent load runs', async () => {
        holdNextSearch();

        void loadSilently();
        await flushPromises();

        expect(grid().props('isLoading')).toBe(false);
    });

    /** @characterization */
    it('hands the new rows to the grid when a silent load finishes', async () => {
        productSearch.mockResolvedValueOnce(searchResult('shirt', 'socks'));

        await loadSilently();

        expect(
            grid()
                .props('dataSource')
                .map((product) => product.name),
        ).toEqual(['shirt', 'socks']);
    });

    /** @characterization */
    it('keeps the selection when a silent load finishes', async () => {
        await selectProduct({ id: 'shirt-id', name: 'shirt' });
        productSearch.mockResolvedValueOnce(searchResult('shirt', 'shoe'));

        await loadSilently();

        expect(Shopware.Store.get('shopwareApps').selectedIds).toEqual(['shirt-id']);
    });
});
