/**
 * @sw-package inventory
 */
import { mountVariantsOverview, openParentProduct } from './fixtures';

type Settlement = 'resolved' | 'rejected' | 'pending';

type VariantsOverview = {
    getList: () => Promise<void>;
};

const variantsResult = { total: 1, first: () => ({ id: 'variant-id' }) };

async function createWrapper(search: jest.Mock) {
    // eslint-disable-next-line sw-test-rules/no-vm-access -- the variants view calls getList() through its ref, and the returned promise is what this spec checks
    return (await mountVariantsOverview({ search })).vm as unknown as VariantsOverview;
}

// An endless load is still pending once the pending requests are done.
async function settlementOf(promise: Promise<void>): Promise<Settlement> {
    let settlement: Settlement = 'pending';
    promise.then(() => (settlement = 'resolved')).catch(() => (settlement = 'rejected'));
    await flushPromises();

    return settlement;
}

describe('src/module/sw-product/component/sw-product-variants/sw-product-variants-overview getList', () => {
    let store: ReturnType<typeof Shopware.Store.get<'swProductDetail'>>;

    beforeEach(() => {
        openParentProduct();
        store = Shopware.Store.get('swProductDetail');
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
