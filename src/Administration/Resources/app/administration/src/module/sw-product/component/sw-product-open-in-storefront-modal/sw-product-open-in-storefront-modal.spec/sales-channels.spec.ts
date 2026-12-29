/**
 * @sw-package inventory
 */
import type CriteriaType from 'src/core/data/criteria.data';
import type { ProductStorefrontUrls } from '../../../service/product-storefront-url.api.service';
import createWrapper, {
    domain,
    domainSkeletons,
    openingLoader,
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
        const { wrapper } = await createWrapper({ salesChannels: [] });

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
        const { wrapper, repository } = await createWrapper({
            salesChannels: [salesChannel({ domains: [domain(), domain({ id: 'german-domain-id' })] })],
            loadProductUrls: () =>
                new Promise((resolve) => {
                    showProductUrls = resolve;
                }),
        });
        const initialSelect = wrapper.find('.sw-product-open-in-storefront-modal__sales-channel-select').element;

        expect(wrapper.findComponent({ name: 'mt-select' }).props('modelValue')).toBe('sales-channel-id');
        expect(openingLoader(wrapper).exists()).toBe(false);
        expect(domainSkeletons(wrapper)).toHaveLength(2);
        expect(repository.search).not.toHaveBeenCalled();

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

    describe('opened without sales channels', () => {
        /**
         * @behavior
         * @see https://github.com/shopware/shopware/pull/23526#discussion_r4769639858
         */
        it('loads the Storefronts of the product with their domains and languages in one request', async () => {
            const { repository, repositoryFactory } = await createWrapper({ salesChannels: null });

            const [criteria] = repository.search.mock.calls[0] as unknown as [CriteriaType];
            expect(repository.search).toHaveBeenCalledTimes(1);
            expect(repositoryFactory.create).toHaveBeenCalledWith('sales_channel');
            expect(criteria.parse().filter).toEqual([
                { type: 'equals', field: 'typeId', value: Shopware.Defaults.storefrontSalesChannelTypeId },
                { type: 'equals', field: 'productVisibilities.productId', value: 'product-id' },
            ]);
            expect(criteria.getAssociation('domains').hasAssociation('language')).toBe(true);
            expect(productStorefrontUrlApiService.fetchProductUrls).toHaveBeenCalledWith('product-id', 'sales-channel-id', [
                domain(),
            ]);
        });

        /**
         * With one Storefront sales channel, the modal first showed the loader, then the sales channel with the loader
         * again, and only then its domains.
         * @regression
         * @see https://github.com/shopware/shopware/pull/23526#pullrequestreview-6237224215
         */
        it('shows the same loader until the product URLs of the only Storefront are loaded', async () => {
            let showStorefronts: (storefronts: unknown) => void = () => {};
            let showProductUrls: (productUrls: ProductStorefrontUrls) => void = () => {};
            const { wrapper } = await createWrapper({
                salesChannels: null,
                loadStorefronts: () =>
                    new Promise((resolve) => {
                        showStorefronts = resolve;
                    }),
                loadProductUrls: () =>
                    new Promise((resolve) => {
                        showProductUrls = resolve;
                    }),
            });
            const initialLoader = openingLoader(wrapper).element;

            showStorefronts([salesChannel()]);
            await flushPromises();

            expect(productStorefrontUrlApiService.fetchProductUrls).toHaveBeenCalledTimes(1);
            expect(openingLoader(wrapper).element).toBe(initialLoader);
            expect(wrapper.find('.sw-product-open-in-storefront-modal__sales-channel-select').exists()).toBe(false);

            showProductUrls(storefrontSalesChannel());
            await flushPromises();

            expect(openingLoader(wrapper).exists()).toBe(false);
            expect(wrapper.findComponent({ name: 'mt-select' }).props('modelValue')).toBe('sales-channel-id');
            expect(wrapper.find('a.sw-product-open-in-storefront-modal__domain').exists()).toBe(true);
        });

        /** @characterization */
        it('lets the user choose between several Storefronts and keeps the select while the domains load', async () => {
            const { wrapper } = await createWrapper({
                salesChannels: null,
                loadStorefronts: () => Promise.resolve([salesChannel({ id: 'a' }), salesChannel({ id: 'b' })]),
                loadProductUrls: () => new Promise(() => {}),
            });

            expect(openingLoader(wrapper).exists()).toBe(false);
            expect(wrapper.findComponent({ name: 'mt-select' }).props('modelValue')).toBeNull();
            expect(productStorefrontUrlApiService.fetchProductUrls).not.toHaveBeenCalled();

            await select(wrapper, 'a');

            expect(openingLoader(wrapper).exists()).toBe(false);
            expect(wrapper.findComponent({ name: 'mt-select' }).props('modelValue')).toBe('a');
            expect(domainSkeletons(wrapper)).toHaveLength(1);
        });

        /** @characterization */
        it('informs that the product is in no Storefront only after loading them', async () => {
            let showStorefronts: (storefronts: unknown) => void = () => {};
            const { wrapper } = await createWrapper({
                salesChannels: null,
                loadStorefronts: () =>
                    new Promise((resolve) => {
                        showStorefronts = resolve;
                    }),
            });

            expect(openingLoader(wrapper).exists()).toBe(true);
            expect(wrapper.find('.sw-product-open-in-storefront-modal__no-sales-channels').exists()).toBe(false);

            showStorefronts([]);
            await flushPromises();

            expect(openingLoader(wrapper).exists()).toBe(false);
            expect(wrapper.find('.sw-product-open-in-storefront-modal__no-sales-channels').exists()).toBe(true);
        });

        /** @characterization */
        it('shows an error and closes when it cannot load them', async () => {
            const notificationSpy = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
            const { wrapper } = await createWrapper({
                salesChannels: null,
                loadStorefronts: () => Promise.reject(new Error('Forbidden')),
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
});
