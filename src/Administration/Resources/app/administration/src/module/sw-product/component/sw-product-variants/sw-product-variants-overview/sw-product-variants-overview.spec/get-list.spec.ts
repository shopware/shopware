/**
 * @sw-package inventory
 */
import { shallowMount } from '@vue/test-utils';
import 'src/module/sw-product/page/sw-product-detail/store';

type Settlement = 'resolved' | 'rejected' | 'pending';

type VariantsOverview = {
    getList: () => Promise<void>;
};

const variantsResult = { total: 1, first: () => ({ id: 'variant-id' }) };

async function createWrapper(search: jest.Mock) {
    const wrapper = shallowMount(await wrapTestComponent('sw-product-variants-overview', { sync: true }), {
        props: {
            productEntity: { id: 'product-id' },
            selectedGroups: [],
        },
        global: {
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

    // eslint-disable-next-line sw-test-rules/no-vm-access -- the variants view calls getList() through its ref, and the returned promise is what this spec checks
    return wrapper.vm as unknown as VariantsOverview;
}

async function settlementOf(promise: Promise<void>): Promise<Settlement> {
    let settlement: Settlement = 'pending';
    promise.then(
        () => {
            settlement = 'resolved';
        },
        () => {
            settlement = 'rejected';
        },
    );
    await flushPromises();

    return settlement;
}

describe('src/module/sw-product/component/sw-product-variants/sw-product-variants-overview getList', () => {
    let store: ReturnType<typeof Shopware.Store.get<'swProductDetail'>>;

    beforeEach(() => {
        store = Shopware.Store.get('swProductDetail');
        store.$reset();
        store.product = { id: 'product-id', parentId: null } as unknown as typeof store.product;
    });

    /** @characterization */
    it('should store the found variants when the variants load succeeds', async () => {
        const overview = await createWrapper(jest.fn(() => Promise.resolve(variantsResult)));

        await overview.getList();

        expect(store.variants).toStrictEqual(variantsResult);
    });

    /** @characterization */
    it('should resolve the variants load for a product without an id', async () => {
        store.product = {} as typeof store.product;
        const overview = await createWrapper(jest.fn(() => Promise.resolve(variantsResult)));

        expect(await settlementOf(overview.getList())).toBe('resolved');
    });

    /** @characterization */
    it('should resolve the variants load for a variant', async () => {
        store.product = { id: 'variant-id', parentId: 'product-id' } as unknown as typeof store.product;
        const overview = await createWrapper(jest.fn(() => Promise.resolve(variantsResult)));

        expect(await settlementOf(overview.getList())).toBe('resolved');
    });

    /** @characterization */
    it('should reject the variants load when the variants search fails', async () => {
        const search = jest.fn(() => Promise.resolve(variantsResult));
        const overview = await createWrapper(search);
        search.mockImplementationOnce(() => Promise.reject(new Error('search failed')));

        expect(await settlementOf(overview.getList())).toBe('rejected');
    });

    /** @characterization */
    it('should end loading when the variants search fails', async () => {
        const search = jest.fn(() => Promise.resolve(variantsResult));
        const overview = await createWrapper(search);
        search.mockImplementationOnce(() => Promise.reject(new Error('search failed')));

        await settlementOf(overview.getList());

        expect(store.isLoading).toBe(false);
    });
});
