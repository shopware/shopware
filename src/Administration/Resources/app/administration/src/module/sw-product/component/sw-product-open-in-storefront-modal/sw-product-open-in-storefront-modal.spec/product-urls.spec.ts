/**
 * @sw-package inventory
 */
import createWrapper, {
    domain,
    domainSkeletons,
    failingReasons,
    productStorefrontUrlApiService,
    salesChannel,
    select,
    storefrontSalesChannel,
} from './create-wrapper';

describe('module/sw-product/component/sw-product-open-in-storefront-modal - product URLs', () => {
    it('loads the only sales channel right away and links its product URL in a new tab', async () => {
        const { wrapper } = await createWrapper();

        const link = wrapper.find('a.sw-product-open-in-storefront-modal__domain');
        expect(productStorefrontUrlApiService.fetchProductUrls).toHaveBeenCalledTimes(1);
        expect(productStorefrontUrlApiService.fetchProductUrls).toHaveBeenCalledWith('product-id', 'sales-channel-id', [
            domain(),
        ]);
        expect(wrapper.findComponent({ name: 'mt-select' }).props('modelValue')).toBe('sales-channel-id');
        expect(failingReasons(wrapper)).toEqual([]);
        expect(link.attributes('href')).toBe('https://shop.test/Shirt/SW10000');
        expect(link.attributes('target')).toBe('_blank');
        expect(link.attributes('rel')).toBe('noopener');
        expect(wrapper.find('.sw-product-open-in-storefront-modal__domains-headline').text()).toBe(
            'sw-product.openInStorefrontModal.labelDomains',
        );
        expect(link.find('.sw-product-open-in-storefront-modal__domain-header').text()).toBe('English');
        expect(link.find('.sw-product-open-in-storefront-modal__domain-url').text()).toBe('https://shop.test/Shirt/SW10000');
    });

    it('marks a domain without an http or https URL as disabled next to the linked domains', async () => {
        const { wrapper } = await createWrapper({
            loadedSalesChannel: storefrontSalesChannel({
                domains: [
                    {
                        id: 'domain-id',
                        url: 'https://shop.test',
                        languageId: 'english-id',
                        productUrl: 'https://shop.test/Shirt/SW10000',
                    },
                    { id: 'invalid-domain-id', url: 'ftp://shop.test', languageId: 'english-id', productUrl: null },
                ],
            }),
        });

        const links = wrapper.findAll('a.sw-product-open-in-storefront-modal__domain');
        const disabledDomain = wrapper.find('.sw-product-open-in-storefront-modal__domain.is--disabled');
        expect(links).toHaveLength(1);
        expect(links[0].attributes('href')).toBe('https://shop.test/Shirt/SW10000');
        expect(disabledDomain.attributes('aria-disabled')).toBe('true');
        expect(disabledDomain.find('.sw-product-open-in-storefront-modal__domain-url').text()).toBe('ftp://shop.test');
        expect(disabledDomain.find('.sw-product-open-in-storefront-modal__domain-hint').exists()).toBe(false);

        const banner = wrapper.find('.sw-product-open-in-storefront-modal__invalid-domains');
        expect(banner.classes()).toContain('mt-banner--attention');
        expect(banner.text()).toBe('sw-product.openInStorefrontModal.infoDomainsWithoutValidUrl ftp://shop.test 1');
    });

    it('explains that the product URLs need an allowlisted IP address in maintenance mode', async () => {
        const notificationSpy = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
        const { wrapper } = await createWrapper({
            salesChannels: [salesChannel({ maintenance: true }), salesChannel({ id: 'other-sales-channel-id' })],
        });
        productStorefrontUrlApiService.fetchProductUrls = jest.fn().mockRejectedValue(
            Object.assign(new Error('Service Unavailable'), {
                response: { status: 503, data: { errors: [{ code: 'FRAMEWORK__API_SALES_CHANNEL_MAINTENANCE_MODE' }] } },
            }),
        );

        await select(wrapper, 'sales-channel-id');

        expect(notificationSpy).not.toHaveBeenCalled();
        expect(wrapper.find('.sw-product-open-in-storefront-modal__maintenance').exists()).toBe(true);
        expect(failingReasons(wrapper)).toEqual(['sw-product.openInStorefrontModal.checks.maintenanceAllowlist']);
    });

    it.each([
        ['an inactive sales channel', 'inactive'],
        ['no sales channel', null],
    ])('stops loading when the selection changes to %s during a request', async (_, nextSalesChannelId) => {
        const { wrapper } = await createWrapper({
            salesChannels: [salesChannel({ id: 'active' }), salesChannel({ id: 'inactive', active: false })],
        });
        productStorefrontUrlApiService.fetchProductUrls = jest.fn(() => new Promise(() => {}));

        await select(wrapper, 'active');
        expect(domainSkeletons(wrapper)).toHaveLength(1);

        await select(wrapper, nextSalesChannelId);

        expect(domainSkeletons(wrapper)).toHaveLength(0);
    });

    it('shows an error and stops loading when the product URLs cannot be loaded', async () => {
        const notificationSpy = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
        const { wrapper } = await createWrapper({
            salesChannels: [salesChannel(), salesChannel({ id: 'other-sales-channel-id' })],
        });
        productStorefrontUrlApiService.fetchProductUrls = jest.fn().mockRejectedValue(new Error('Server error'));

        await select(wrapper, 'sales-channel-id');

        expect(notificationSpy).toHaveBeenCalledWith(
            expect.objectContaining({
                variant: 'error',
                message: 'sw-product.openInStorefrontModal.notificationOpenInStorefrontError',
            }),
        );
        expect(domainSkeletons(wrapper)).toHaveLength(0);
        expect(wrapper.find('.sw-product-open-in-storefront-modal__result').exists()).toBe(false);
    });

    /** @characterization */
    it('loads the product URLs again when the sales channel changes after an error', async () => {
        const { wrapper } = await createWrapper({
            salesChannels: [salesChannel({ id: 'a' }), salesChannel({ id: 'b' })],
        });
        productStorefrontUrlApiService.fetchProductUrls = jest
            .fn()
            .mockRejectedValueOnce(new Error('Server error'))
            .mockResolvedValueOnce(storefrontSalesChannel());

        await select(wrapper, 'a');
        await select(wrapper, 'b');

        expect(wrapper.find('a.sw-product-open-in-storefront-modal__domain').exists()).toBe(true);
    });
});
