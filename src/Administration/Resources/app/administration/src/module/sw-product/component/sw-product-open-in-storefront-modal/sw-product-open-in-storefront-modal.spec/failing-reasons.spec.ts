/**
 * @sw-package inventory
 */
import createWrapper, { failingReasons, productStorefrontUrlApiService, salesChannel, unreachable } from './create-wrapper';

describe('module/sw-product/component/sw-product-open-in-storefront-modal - failing reasons', () => {
    it('names an inactive sales channel without asking the Storefront', async () => {
        const { wrapper } = await createWrapper({ salesChannels: [salesChannel({ active: false })] });

        expect(productStorefrontUrlApiService.fetchProductUrls).not.toHaveBeenCalled();
        expect(failingReasons(wrapper)).toEqual(['sw-product.openInStorefrontModal.checks.salesChannelActive']);
    });

    it.each([
        ['a sales channel without domain', { loadedSalesChannel: null }, 'hasDomain'],
        ['the general reason for an active product', unreachable, 'storefrontShowsProduct'],
        [
            'an inactive product, also when a variant inherits it',
            { ...unreachable, product: { active: null }, parentProduct: { active: false } },
            'productActive',
        ],
        [
            'a saved inactive product with unsaved activation',
            { ...unreachable, product: { active: false }, productDraft: { active: true } },
            'productActive',
        ],
        [
            'the general reason for a saved active product with unsaved deactivation',
            { ...unreachable, productDraft: { active: false } },
            'storefrontShowsProduct',
        ],
        [
            'a saved sold-out clearance sale product with an unsaved change of clearance sale',
            {
                ...unreachable,
                product: { isCloseout: null, available: false },
                parentProduct: { isCloseout: true },
                parentProductDraft: { isCloseout: false },
            },
            'inStock',
        ],
        [
            'a sold-out clearance sale product hidden by the sales channel',
            { ...unreachable, product: { isCloseout: true, available: false } },
            'inStock',
        ],
        [
            'the general reason when the sales channel shows sold-out clearance sale products',
            { ...unreachable, product: { isCloseout: true, available: false }, hideCloseoutProducts: false },
            'storefrontShowsProduct',
        ],
        [
            'the stock as possible reason when the setting cannot be read',
            {
                ...unreachable,
                product: { isCloseout: null, available: false },
                parentProduct: { isCloseout: true },
                canReadConfig: false,
            },
            'inStockPossibly',
        ],
        ['a parent without available variants', { ...unreachable, product: { childCount: 2 } }, 'inStock'],
        [
            'the general reason for a parent with an available variant',
            { ...unreachable, product: { childCount: 2 }, availableVariants: 1 },
            'storefrontShowsProduct',
        ],
    ])('names %s', async (_, options, reason) => {
        const { wrapper } = await createWrapper(options);

        expect(failingReasons(wrapper)).toEqual([`sw-product.openInStorefrontModal.checks.${reason}`]);
        expect(wrapper.find('.sw-product-open-in-storefront-modal__check').classes()).toContain('mt-banner--attention');
        expect(wrapper.find('.sw-product-open-in-storefront-modal__domain').exists()).toBe(false);
        expect(wrapper.find('.sw-product-open-in-storefront-modal__domains-headline').exists()).toBe(false);
    });

    it('looks for one available variant without counting all of them', async () => {
        const { repository } = await createWrapper({ ...unreachable, product: { childCount: 2 } });

        const [criteria] = repository.searchIds.mock.calls[0] as [{ parse: () => Record<string, unknown> }];
        expect(criteria.parse()).toEqual(expect.objectContaining({ limit: 1, 'total-count-mode': 0 }));
    });

    it('does not check the stock when the Storefront shows the product', async () => {
        const { repository, systemConfigApiService } = await createWrapper({ product: { childCount: 2 } });

        expect(repository.searchIds).not.toHaveBeenCalled();
        expect(repository.search).toHaveBeenCalledTimes(1);
        expect(systemConfigApiService.getValues).not.toHaveBeenCalled();
    });
});
