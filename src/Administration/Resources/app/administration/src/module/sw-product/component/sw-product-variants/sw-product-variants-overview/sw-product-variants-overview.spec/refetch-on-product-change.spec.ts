/**
 * @sw-package inventory
 */
import { copilot, mountVariantsOverview, openParentProduct } from './fixtures';

const { Criteria } = Shopware.Data;
const variants = (stock: number) => Object.assign([{ id: 'variant-id', stock }], { total: 100 });

// Opens the variants; the product search finds the variant with a stock of 5.
async function openVariants(query?: Record<string, string>, productType?: string) {
    const search = jest.fn<Promise<ReturnType<typeof variants>>, [InstanceType<typeof Criteria>]>();
    search.mockResolvedValue(variants(5));

    return { wrapper: await mountVariantsOverview({ search }, { query, productType }), search };
}

async function publishVariantChange(operation: 'upsert' | 'delete' = 'upsert'): Promise<void> {
    Shopware.Service('entityChangeService').publish([{ entity: 'product', ids: ['variant-id'], operation }], copilot);
    await flushPromises();
}

describe('src/module/sw-product/component/sw-product-variants/sw-product-variants-overview refetch on product change', () => {
    beforeEach(openParentProduct);

    /** @characterization */
    it('should show the new stock of a variant after a product change', async () => {
        const { wrapper, search } = await openVariants();
        search.mockResolvedValueOnce(variants(3));
        await publishVariantChange();

        expect(wrapper.get('table').text()).toBe('3');
    });

    /** @characterization */
    it('should drop a variant from the list after an app deleted it', async () => {
        const { wrapper, search } = await openVariants();
        search.mockResolvedValueOnce(Object.assign([], { total: 0 }));
        await publishVariantChange('delete');

        expect(wrapper.get('table').text()).toBe('');
    });

    /** @characterization */
    it('should keep showing the variants without a loader while they reload after a product change', async () => {
        const { wrapper, search } = await openVariants();
        search.mockReturnValueOnce(new Promise(() => {}));
        await publishVariantChange();

        expect(wrapper.get('table').attributes('aria-busy')).toBe('false');
    });

    /** @characterization */
    it('should keep the loader of a running variants load when a reload after a product change ends', async () => {
        const { wrapper, search } = await openVariants();
        search.mockReturnValueOnce(new Promise(() => {}));
        await wrapper.setProps({ productType: 'digital' } as object);
        await publishVariantChange();

        expect(wrapper.get('table').attributes('aria-busy')).toBe('true');
    });

    /** @characterization */
    it('should keep the variants of a later load when a reload after a product change ends after it', async () => {
        const { wrapper, search } = await openVariants();
        let endReload: (result: ReturnType<typeof variants>) => void = () => {};
        search.mockReturnValueOnce(new Promise((resolve) => (endReload = resolve)));
        await publishVariantChange();
        search.mockResolvedValueOnce(variants(3));
        await wrapper.setProps({ productType: 'digital' } as object);
        await flushPromises();

        endReload(variants(7));
        await flushPromises();

        expect(wrapper.get('table').text()).toBe('3');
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
