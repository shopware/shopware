/**
 * @sw-package inventory
 */
import type { ProductStorefrontUrls } from '../../../service/product-storefront-url.api.service';
import createWrapper, {
    domain,
    domainSkeletons,
    productStorefrontUrlApiService,
    salesChannel,
    select,
    storefrontSalesChannel,
} from './create-wrapper';

describe('module/sw-product/component/sw-product-open-in-storefront-modal - sales channels', () => {
    it('loads nothing before a sales channel is selected', async () => {
        const { wrapper } = await createWrapper({
            salesChannels: [
                salesChannel({ id: 'b', translated: { name: 'Beta' } }),
                salesChannel({ id: 'a', translated: { name: 'Alpha' } }),
            ],
        });

        expect(productStorefrontUrlApiService.fetchProductUrls).not.toHaveBeenCalled();
        expect(domainSkeletons(wrapper)).toHaveLength(0);
        expect(wrapper.findComponent({ name: 'mt-select' }).props('hideClearableButton')).toBe(true);
        expect(wrapper.findComponent({ name: 'mt-select' }).props('options')).toEqual([
            { value: 'a', label: 'Alpha' },
            { value: 'b', label: 'Beta' },
        ]);
        expect(wrapper.find('.sw-product-open-in-storefront-modal__result').exists()).toBe(false);
    });

    it('informs when the product is not assigned to a Storefront sales channel', async () => {
        const { wrapper } = await createWrapper({
            salesChannels: [salesChannel({ typeId: Shopware.Defaults.apiSalesChannelTypeId })],
        });

        expect(wrapper.find('.sw-product-open-in-storefront-modal__no-sales-channels').exists()).toBe(true);
        expect(wrapper.find('.sw-product-open-in-storefront-modal__sales-channel-select').exists()).toBe(false);
        expect(productStorefrontUrlApiService.fetchProductUrls).not.toHaveBeenCalled();
    });

    /**
     * With one Storefront sales channel, the modal first showed the loader, then the sales channel with the loader
     * again, and only then its domains.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23526#pullrequestreview-6237224215
     */
    it('shows the only sales channel right away and fills in its domains in place', async () => {
        let showProductUrls: (productUrls: ProductStorefrontUrls) => void = () => {};
        const { wrapper } = await createWrapper({
            salesChannels: [salesChannel({ domains: [domain(), domain({ id: 'german-domain-id' })] })],
            loadProductUrls: () =>
                new Promise((resolve) => {
                    showProductUrls = resolve;
                }),
        });
        const initialSelect = wrapper.find('.sw-product-open-in-storefront-modal__sales-channel-select').element;

        expect(wrapper.findComponent({ name: 'mt-select' }).props('modelValue')).toBe('sales-channel-id');
        expect(wrapper.findComponent({ name: 'mt-loader' }).exists()).toBe(false);
        expect(domainSkeletons(wrapper)).toHaveLength(2);

        showProductUrls(storefrontSalesChannel());
        await flushPromises();

        expect(wrapper.find('.sw-product-open-in-storefront-modal__sales-channel-select').element).toBe(initialSelect);
        expect(domainSkeletons(wrapper)).toHaveLength(0);
        expect(wrapper.find('a.sw-product-open-in-storefront-modal__domain').exists()).toBe(true);
    });

    /** @characterization */
    it('asks for the product URLs of the domains the selected sales channel was passed with', async () => {
        const { wrapper } = await createWrapper({
            salesChannels: [
                salesChannel({ id: 'a', domains: [domain({ id: 'domain-a' })] }),
                salesChannel({ id: 'b', domains: [domain({ id: 'domain-b' })] }),
            ],
        });

        await select(wrapper, 'a');
        await select(wrapper, 'b');

        expect(productStorefrontUrlApiService.fetchProductUrls.mock.calls).toEqual([
            ['product-id', 'a', [domain({ id: 'domain-a' })]],
            ['product-id', 'b', [domain({ id: 'domain-b' })]],
        ]);
    });
});
