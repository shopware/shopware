/**
 * @sw-package inventory
 */
import type CriteriaType from 'src/core/data/criteria.data';
import type { ProductStorefrontUrls } from '../../../service/product-storefront-url.api.service';
import createWrapper, {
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
        expect(wrapper.find('mt-loader-stub').exists()).toBe(false);
        expect(wrapper.findComponent({ name: 'mt-select' }).props('hideClearableButton')).toBe(true);
        expect(wrapper.findComponent({ name: 'mt-select' }).props('options')).toEqual([
            { value: 'a', label: 'Alpha' },
            { value: 'b', label: 'Beta' },
        ]);
        expect(wrapper.find('.sw-product-open-in-storefront-modal__result').exists()).toBe(false);
    });

    it('informs when the product is not assigned to a Storefront sales channel', async () => {
        const { wrapper } = await createWrapper({ salesChannels: [] });

        expect(wrapper.find('.sw-product-open-in-storefront-modal__no-sales-channels').exists()).toBe(true);
        expect(wrapper.find('.sw-product-open-in-storefront-modal__sales-channel-select').exists()).toBe(false);
    });

    it('loads the Storefront sales channels of the product with their domains and languages in one request', async () => {
        const { repository, repositoryFactory } = await createWrapper();

        const [criteria] = repository.search.mock.calls[0] as unknown as [CriteriaType];
        expect(repositoryFactory.create).toHaveBeenCalledWith('sales_channel');
        expect(criteria.parse()).toEqual(
            expect.objectContaining({
                filter: [
                    { type: 'equals', field: 'typeId', value: Shopware.Defaults.storefrontSalesChannelTypeId },
                    { type: 'equals', field: 'productVisibilities.productId', value: 'product-id' },
                ],
            }),
        );
        expect(criteria.getAssociation('domains').hasAssociation('language')).toBe(true);
        expect(repository.search).toHaveBeenCalledTimes(1);
    });

    /**
     * A variant that inherits its parent's visibilities has no rows of its own, so the search uses the parent ID.
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23526#discussion_r4795370030
     */
    it.each([
        [
            'the variant for a variant with visibilities of its own',
            { visibilities: [{}] },
            {},
            'product-id',
        ],
        [
            'the parent for a variant that inherits its visibilities',
            { visibilities: [] },
            {},
            'parent-id',
        ],
        [
            'the parent for a variant with unsaved visibilities of its own',
            { visibilities: [] },
            { visibilities: [{}] },
            'parent-id',
        ],
    ])('loads the sales channels of %s', async (_, product, productDraft, visibilityProductId) => {
        const { repository } = await createWrapper({
            product: { parentId: 'parent-id', ...product },
            productDraft,
            parentProduct: {},
        });

        const [criteria] = repository.search.mock.calls[0] as unknown as [CriteriaType];
        expect(criteria.parse().filter).toContainEqual({
            type: 'equals',
            field: 'productVisibilities.productId',
            value: visibilityProductId,
        });
        expect(productStorefrontUrlApiService.fetchProductUrls).toHaveBeenCalledWith(
            'product-id',
            'sales-channel-id',
            salesChannel().domains,
        );
    });

    it('shows the loader instead of the missing sales channel hint while it loads them', async () => {
        let resolveSalesChannels: (salesChannels: unknown) => void = () => {};
        const { wrapper } = await createWrapper({
            loadSalesChannels: () =>
                new Promise((resolve) => {
                    resolveSalesChannels = resolve;
                }),
        });

        expect(wrapper.find('mt-loader-stub').exists()).toBe(true);
        expect(wrapper.find('.sw-product-open-in-storefront-modal__no-sales-channels').exists()).toBe(false);

        resolveSalesChannels([]);
        await flushPromises();

        expect(wrapper.find('mt-loader-stub').exists()).toBe(false);
        expect(wrapper.find('.sw-product-open-in-storefront-modal__no-sales-channels').exists()).toBe(true);
    });

    /**
     * With one Storefront sales channel, the modal first showed the loader, then the sales channel with the loader
     * again, and only then its domains.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23526#pullrequestreview-6237224215
     */
    it('shows only the loader until the product URLs of the only sales channel are loaded', async () => {
        const loaderMounted = jest.fn();
        let resolveProductUrls: (productUrls: ProductStorefrontUrls) => void = () => {};
        const { wrapper } = await createWrapper({
            loadProductUrls: () =>
                new Promise((resolve) => {
                    resolveProductUrls = resolve;
                }),
            stubs: { 'mt-loader': { template: '<div class="mt-loader" />', mounted: loaderMounted } },
        });

        expect(wrapper.find('.mt-loader').exists()).toBe(true);
        expect(wrapper.find('.sw-product-open-in-storefront-modal__description').exists()).toBe(false);
        expect(wrapper.find('.sw-product-open-in-storefront-modal__sales-channel-select').exists()).toBe(false);

        resolveProductUrls(storefrontSalesChannel());
        await flushPromises();

        expect(loaderMounted).toHaveBeenCalledTimes(1);
        expect(wrapper.find('.mt-loader').exists()).toBe(false);
        expect(wrapper.find('.sw-product-open-in-storefront-modal__sales-channel-select').exists()).toBe(true);
        expect(wrapper.find('a.sw-product-open-in-storefront-modal__domain').exists()).toBe(true);
    });

    /** @characterization */
    it('keeps the sales channel select and shows the loader below it while another sales channel loads', async () => {
        const { wrapper } = await createWrapper({
            salesChannels: [salesChannel({ id: 'a' }), salesChannel({ id: 'b' })],
        });
        productStorefrontUrlApiService.fetchProductUrls = jest.fn(() => new Promise(() => {}));

        await select(wrapper, 'a');

        expect(wrapper.find('.sw-product-open-in-storefront-modal__sales-channel-select').exists()).toBe(true);
        expect(wrapper.find('.sw-product-open-in-storefront-modal__result-loader mt-loader-stub').exists()).toBe(true);
        expect(wrapper.findAll('mt-loader-stub')).toHaveLength(1);
    });

    it('shows an error and closes when it cannot load them', async () => {
        const notificationSpy = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
        const { wrapper } = await createWrapper({
            loadSalesChannels: () => Promise.reject(new Error('Forbidden')),
        });

        expect(notificationSpy).toHaveBeenCalledWith(
            expect.objectContaining({
                variant: 'error',
                message: 'sw-product.openInStorefrontModal.notificationOpenInStorefrontError',
            }),
        );
        expect(wrapper.emitted('modal-close')).toHaveLength(1);
    });
});
