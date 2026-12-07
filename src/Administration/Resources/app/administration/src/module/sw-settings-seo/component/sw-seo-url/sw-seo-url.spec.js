/**
 * @sw-package inventory
 */

import { mount } from '@vue/test-utils';

// from Defaults.php
const STOREFRONT_TYPE_ID = '8a243080f92e4c719546314b577cf82b';
const HEADLESS_TYPE_ID = 'f183ee5650cf4bdb8a774337575067a6';
const PRODUCT_COMPARISON_TYPE_ID = 'ed535e5722134ac1aa6524f73e26881b';
const AGENTIC_COMMERCE_TYPE_ID = '5e29f9890c4d4d519a1c7f9d5c24b7c1';

const STOREFRONT_SALES_CHANNEL_ID = '863137935ecf48999d69096de547b090';
const HEADLESS_SALES_CHANNEL_ID = 'headless-sales-channel-id';
const HEADLESS_NO_DOMAIN_SALES_CHANNEL_ID = 'headless-no-domain-sales-channel-id';
const PRODUCT_COMPARISON_SALES_CHANNEL_ID = 'product-comparison-sales-channel-id';
const AGENTIC_COMMERCE_SALES_CHANNEL_ID = 'agentic-commerce-sales-channel-id';

const FK = '4066b6039fcf41f089bdf859cc6ce662';
const LANGUAGE_ID = '2fbb5fe2e29a4d70aa5854ce7ce3e20b'; // Shopware.Context.api.languageId in tests

const HEADLESS_DOMAIN = 'https://headless.example.com';

const SALES_CHANNELS = [
    { id: STOREFRONT_SALES_CHANNEL_ID, typeId: STOREFRONT_TYPE_ID },
    {
        id: HEADLESS_SALES_CHANNEL_ID,
        typeId: HEADLESS_TYPE_ID,
        domains: [{ isExternalStorefront: true, languageId: LANGUAGE_ID, url: HEADLESS_DOMAIN }],
    },
    { id: HEADLESS_NO_DOMAIN_SALES_CHANNEL_ID, typeId: HEADLESS_TYPE_ID, domains: [{ isExternalStorefront: false }] },
    { id: PRODUCT_COMPARISON_SALES_CHANNEL_ID, typeId: PRODUCT_COMPARISON_TYPE_ID },
    { id: AGENTIC_COMMERCE_SALES_CHANNEL_ID, typeId: AGENTIC_COMMERCE_TYPE_ID },
];

function createEntityCollection(entities = []) {
    return new Shopware.Data.EntityCollection('collection', 'collection', {}, null, entities);
}

function setSalesChannels(channels = SALES_CHANNELS) {
    Shopware.Store.get('swSeoUrl').salesChannelCollection = createEntityCollection(channels);
}

function seoUrl(overrides = {}) {
    return {
        id: 'c0221c1f712a4f369a79e924a10fa398',
        foreignKey: FK,
        languageId: '12345678',
        pathInfo: `/detail/${FK}`,
        routeName: 'frontend.detail.page',
        salesChannelId: null,
        seoPathInfo: 'Awesome-product/',
        ...overrides,
    };
}

function expectedCurrentSeoUrl({ routeName, pathInfo, salesChannelId, foreignKey = FK }) {
    return { foreignKey, isCanonical: true, languageId: LANGUAGE_ID, pathInfo, routeName, salesChannelId, isModified: true };
}

let salesChannelSearchCriteria = [];

async function createWrapper(stubs = {}) {
    return mount(await wrapTestComponent('sw-seo-url', { sync: true }), {
        global: {
            renderStubDefaultSlot: true,
            stubs: {
                'mt-card': { template: '<div><slot name="toolbar"></slot></div>' },
                'sw-sales-channel-switch': true,
                'sw-text-field': true,
                'sw-inherit-wrapper': true,
                ...stubs,
            },
            provide: {
                repositoryFactory: {
                    create: (entity) => ({
                        search: (criteria) => {
                            if (entity !== 'sales_channel') {
                                return Promise.resolve([]);
                            }

                            salesChannelSearchCriteria.push(criteria);

                            const { ids } = criteria;

                            return Promise.resolve(
                                createEntityCollection(
                                    ids.length ? SALES_CHANNELS.filter(({ id }) => ids.includes(id)) : SALES_CHANNELS,
                                ),
                            );
                        },
                        create: () => ({}),
                        schema: { entity: {} },
                    }),
                },
            },
        },
    });
}

describe('src/module/sw-settings-seo/component/sw-seo-url', () => {
    let wrapper;

    beforeEach(async () => {
        global.activeAclRoles = ['sales_channel_domain:read'];
        salesChannelSearchCriteria = [];
        wrapper = await createWrapper();
        Shopware.Store.get('swSeoUrl').currentSeoUrl = '';
    });

    it('sales channel switch should not be disabled', async () => {
        await wrapper.setData({ showEmptySeoUrlError: false });

        expect(wrapper.find('sw-sales-channel-switch-stub').attributes().disabled).toBeUndefined();
    });

    it('sales channel switch should be disabled', async () => {
        wrapper.vm.showEmptySeoUrlError = false;
        await wrapper.setProps({ disabled: true });

        expect(wrapper.find('sw-sales-channel-switch-stub').attributes().disabled).toBe('true');
    });

    it('should update currentSeoUrl when defaultSeoUrl empty', async () => {
        await wrapper.setProps({
            urls: [
                seoUrl({
                    pathInfo: `/navigation/${FK}`,
                    routeName: 'frontend.navigation.page',
                    salesChannelId: STOREFRONT_SALES_CHANNEL_ID,
                    seoPathInfo: 'Computers/',
                }),
            ],
            salesChannelId: STOREFRONT_SALES_CHANNEL_ID,
        });
        await wrapper.setData({ showEmptySeoUrlError: false, currentSalesChannelId: STOREFRONT_SALES_CHANNEL_ID });
        await flushPromises();

        await wrapper.vm.refreshCurrentSeoUrl();

        expect(wrapper.vm.defaultSeoUrl).toEqual({});
        expect(wrapper.vm.currentSeoUrl).toEqual(
            expectedCurrentSeoUrl({
                routeName: 'frontend.navigation.page',
                pathInfo: `/navigation/${FK}`,
                salesChannelId: STOREFRONT_SALES_CHANNEL_ID,
            }),
        );
    });

    it('should update currentSeoUrl when defaultSeoUrl empty and the salesChannel has no seo urls yet', async () => {
        await wrapper.setProps({
            // the seo url belongs to another sales channel, so no default seo url exists for the selected one
            urls: [
                seoUrl({
                    pathInfo: `/navigation/${FK}`,
                    routeName: 'frontend.navigation.page',
                    salesChannelId: FK,
                    seoPathInfo: 'Computers/',
                }),
            ],
            salesChannelId: 'a-sales-channel-without-seo-urls',
        });
        await wrapper.setData({ showEmptySeoUrlError: false, currentSalesChannelId: STOREFRONT_SALES_CHANNEL_ID });
        await flushPromises();

        await wrapper.vm.refreshCurrentSeoUrl();

        expect(wrapper.vm.defaultSeoUrl).toEqual({});
        expect(wrapper.vm.currentSeoUrl).toEqual(
            expectedCurrentSeoUrl({
                routeName: 'frontend.navigation.page',
                pathInfo: `/navigation/${FK}`,
                salesChannelId: STOREFRONT_SALES_CHANNEL_ID,
            }),
        );
    });

    it.each([['seo/url%/1'], ['foo/bar#baz'], ['foo\\bar']])(
        'reports a validation error for disallowed character in "%s"',
        async (invalidPath) => {
            Shopware.Store.get('swSeoUrl').currentSeoUrl = {
                seoPathInfo: invalidPath,
            };

            expect(wrapper.vm.seoPathInfoError).toEqual(
                expect.objectContaining({ code: 'CONTENT__SEO_URL_INVALID_CHARACTERS' }),
            );
        },
    );

    it.each([
        ['Computers/Laptops'],
        ['Pepper-white-ground-pearl/SW10098'],
        ['foo/bar?x=1'],
        ['caf%C3%A9/SW10098'],
        // headless channels store absolute URLs; they must not be flagged either
        ['https://example.com/product'],
        [''],
        [null],
    ])('accepts "%s" as SEO path', async (validPath) => {
        Shopware.Store.get('swSeoUrl').currentSeoUrl = {
            seoPathInfo: validPath,
        };

        expect(wrapper.vm.seoPathInfoError).toBeNull();
    });

    it('should update currentSeoUrl when defaultSeoUrl not empty', async () => {
        const defaultSeoUrl = {
            id: '123456789',
            foreignKey: '12345678910111213',
            languageId: '1234567891011',
            pathInfo: '/navigation/123456789',
            routeName: 'frontend.product-detail.page',
            salesChannelId: null,
            seoPathInfo: 'Product-detail/',
        };

        await wrapper.setProps({
            urls: [
                seoUrl({
                    pathInfo: `/navigation/${FK}`,
                    routeName: 'frontend.navigation.page',
                    salesChannelId: STOREFRONT_SALES_CHANNEL_ID,
                    seoPathInfo: 'Computers/',
                }),
                defaultSeoUrl,
            ],
            salesChannelId: STOREFRONT_SALES_CHANNEL_ID,
        });
        await wrapper.setData({ showEmptySeoUrlError: false, currentSalesChannelId: STOREFRONT_SALES_CHANNEL_ID });
        await flushPromises();

        await wrapper.vm.refreshCurrentSeoUrl();

        expect(wrapper.vm.defaultSeoUrl).toEqual(defaultSeoUrl);
        expect(wrapper.vm.currentSeoUrl).toEqual(
            expectedCurrentSeoUrl({
                foreignKey: '12345678910111213',
                routeName: 'frontend.product-detail.page',
                pathInfo: '/navigation/123456789',
                salesChannelId: STOREFRONT_SALES_CHANNEL_ID,
            }),
        );
    });

    it.each([
        ['storefront', STOREFRONT_SALES_CHANNEL_ID, false],
        ['headless', HEADLESS_SALES_CHANNEL_ID, false],
        ['product comparison', PRODUCT_COMPARISON_SALES_CHANNEL_ID, true],
        ['agentic commerce', AGENTIC_COMMERCE_SALES_CHANNEL_ID, true],
        ['none selected', null, false],
    ])('should flag SEO URL support for a %s sales channel', async (_, salesChannelId, unsupported) => {
        setSalesChannels();

        wrapper.vm.currentSalesChannelId = salesChannelId;

        expect(wrapper.vm.isUnsupportedSalesChannel).toBe(unsupported);
    });

    it('should only expose the not-supported help text for unsupported sales channel types', async () => {
        setSalesChannels();

        // headless is allowed and shows no help text, product comparison is not
        wrapper.vm.currentSalesChannelId = HEADLESS_SALES_CHANNEL_ID;
        expect(wrapper.vm.seoUrlHelptext).toBeNull();

        wrapper.vm.currentSalesChannelId = PRODUCT_COMPARISON_SALES_CHANNEL_ID;
        expect(wrapper.vm.seoUrlHelptext).toBe('sw-seo-url.textSeoUrlsNotSupported');
    });

    it('should not flag a relative seo path for a headless sales channel', async () => {
        setSalesChannels();
        Shopware.Store.get('swSeoUrl').currentSeoUrl = { seoPathInfo: 'some/relative/path' };

        wrapper.vm.currentSalesChannelId = HEADLESS_SALES_CHANNEL_ID;

        // headless templates may be relative (resolved against the sales channel domain), so no error
        expect(wrapper.vm.seoPathInfoError).toBeNull();
    });

    it('does not map the storefront fallback url for a storefront sales channel', async () => {
        setSalesChannels();

        await wrapper.setProps({
            urls: [
                seoUrl({
                    pathInfo: `/navigation/${FK}`,
                    routeName: 'frontend.navigation.page',
                    salesChannelId: FK,
                    seoPathInfo: 'Computers/',
                }),
            ],
            salesChannelId: STOREFRONT_SALES_CHANNEL_ID,
        });
        await wrapper.setData({ showEmptySeoUrlError: false, currentSalesChannelId: STOREFRONT_SALES_CHANNEL_ID });
        await flushPromises();

        await wrapper.vm.refreshCurrentSeoUrl();

        expect(wrapper.vm.currentSeoUrl).toEqual(
            expectedCurrentSeoUrl({
                routeName: 'frontend.navigation.page',
                pathInfo: `/navigation/${FK}`,
                salesChannelId: STOREFRONT_SALES_CHANNEL_ID,
            }),
        );
    });

    it('shows the external-storefront requirement help text and disables input for a headless channel without a matching domain', async () => {
        setSalesChannels();

        wrapper.vm.currentSalesChannelId = HEADLESS_NO_DOMAIN_SALES_CHANNEL_ID;

        expect(wrapper.vm.headlessExternalStorefrontUrl).toBeNull();
        expect(wrapper.vm.seoUrlHelptext).toBe('sw-seo-url-template-card.general.textExternalStorefrontRequired');
        expect(wrapper.vm.allowInput).toBe(false);
    });

    it('exposes the external storefront domain with a trailing slash as prefix for a headless sales channel', async () => {
        setSalesChannels();

        wrapper.vm.currentSalesChannelId = HEADLESS_SALES_CHANNEL_ID;

        expect(wrapper.vm.headlessExternalStorefrontUrl).toBe(`${HEADLESS_DOMAIN}/`);
        expect(wrapper.vm.seoUrlHelptext).toBeNull();
        expect(wrapper.vm.allowInput).toBe(true);
    });

    it('does not require an external storefront domain for a non-headless sales channel', async () => {
        setSalesChannels();

        wrapper.vm.currentSalesChannelId = STOREFRONT_SALES_CHANNEL_ID;

        expect(wrapper.vm.headlessExternalStorefrontUrl).toBeNull();
        expect(wrapper.vm.seoUrlHelptext).toBeNull();
        expect(wrapper.vm.allowInput).toBe(true);
    });

    it('loads the sales channel domains only with the sales_channel_domain:read privilege', async () => {
        wrapper.unmount();
        salesChannelSearchCriteria = [];
        global.activeAclRoles = [];
        wrapper = await createWrapper();
        await flushPromises();

        setSalesChannels([SALES_CHANNELS[0]]);
        await wrapper.setData({ showEmptySeoUrlError: false });
        wrapper.findComponent('sw-sales-channel-switch-stub').vm.$emit('change-sales-channel-id', HEADLESS_SALES_CHANNEL_ID);
        await flushPromises();

        expect(salesChannelSearchCriteria).toHaveLength(2);
        salesChannelSearchCriteria.forEach((criteria) => {
            expect(criteria.hasAssociation('type')).toBe(true);
            expect(criteria.hasAssociation('domains')).toBe(false);
        });
    });

    it('does not report a missing external storefront domain for a headless channel when the domains are not readable', async () => {
        wrapper.unmount();
        global.activeAclRoles = [];
        wrapper = await createWrapper({
            'mt-card': { template: '<div><slot name="toolbar"></slot><slot></slot></div>' },
            'sw-inherit-wrapper': {
                template: '<div><slot name="content" v-bind="{ isInherited: false, currentValue: null }"></slot></div>',
            },
            'mt-text-field': {
                props: ['disabled', 'helpText'],
                template: '<div class="mt-text-field"><slot name="prefix"></slot></div>',
            },
        });
        await flushPromises();
        setSalesChannels([{ id: HEADLESS_SALES_CHANNEL_ID, typeId: HEADLESS_TYPE_ID }]);
        await wrapper.setData({ showEmptySeoUrlError: false, currentSalesChannelId: HEADLESS_SALES_CHANNEL_ID });

        const seoPathField = wrapper.findComponent('.mt-text-field');
        expect(seoPathField.props('disabled')).toBe(false);
        expect(seoPathField.props('helpText')).toBeNull();
        expect(seoPathField.text()).toBe('');
    });

    /**
     * The SEO tab let headless sales channels outside the first loaded page edit their SEO path.
     * @regression
     * @see https://github.com/shopware/shopware/pull/22017
     */
    it('loads a selected sales channel that is not part of the initially loaded sales channels', async () => {
        wrapper.unmount();
        wrapper = await createWrapper({
            'mt-card': { template: '<div><slot name="toolbar"></slot><slot></slot></div>' },
            'sw-inherit-wrapper': {
                template: '<div><slot name="content" v-bind="{ isInherited: false, currentValue: null }"></slot></div>',
            },
            'mt-text-field': {
                props: ['disabled', 'disableInheritanceToggle', 'helpText'],
                template: '<input class="mt-text-field">',
            },
        });
        await flushPromises();
        // with many sales channels, the initially loaded page does not contain every sales channel
        setSalesChannels([SALES_CHANNELS[0]]);
        await wrapper.setData({ showEmptySeoUrlError: false });

        wrapper
            .findComponent('sw-sales-channel-switch-stub')
            .vm.$emit('change-sales-channel-id', PRODUCT_COMPARISON_SALES_CHANNEL_ID);
        await flushPromises();

        expect(Shopware.Store.get('swSeoUrl').salesChannelCollection.has(PRODUCT_COMPARISON_SALES_CHANNEL_ID)).toBe(true);
        const seoPathField = wrapper.findComponent('.mt-text-field');
        expect(seoPathField.props('disabled')).toBe(true);
        expect(seoPathField.props('disableInheritanceToggle')).toBe(true);
        expect(seoPathField.props('helpText')).toBe('sw-seo-url.textSeoUrlsNotSupported');
    });
});
