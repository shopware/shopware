/* eslint-disable sw-test-rules/test-file-max-lines-warning, sw-test-rules/test-file-max-lines-error -- Legacy spec exceeds the current file-size limit. */

/**
 * @sw-package inventory
 */

import { mount } from '@vue/test-utils';
import { nextTick } from 'vue';
import { deprecations } from 'test/_helper_/deprecations';
import 'src/module/sw-settings-seo/component/sw-seo-url/store';

const defaultSalesChannelData = {
    'core.defaultSalesChannel.active': false,
    'core.defaultSalesChannel.salesChannel': ['98432def39fc4624b33213a56b8c944d'],
    'core.defaultSalesChannel.visibility': {
        '98432def39fc4624b33213a56b8c944d': 10,
    },
};

describe('module/sw-product/page/sw-product-detail', () => {
    const updateCanonicalUrlMock = jest.fn(() => Promise.resolve());

    async function createWrapper(
        searchFunction = () => Promise.resolve([]),
        getFunction = () => {
            return Promise.resolve({ variation: [] });
        },
        productId = '1234',
        { routeName = 'sw.product.detail.base', routerPush = jest.fn(), routedComponent = null } = {},
    ) {
        return mount(await wrapTestComponent('sw-product-detail', { sync: true }), {
            global: {
                mocks: {
                    $route: {
                        name: routeName,
                        params: {
                            id: productId,
                        },
                    },
                    $router: {
                        push: routerPush,
                    },
                },
                provide: {
                    numberRangeService: {
                        reserve: () => Promise.resolve({ number: 1 }),
                    },
                    seoUrlService: { updateCanonicalUrl: updateCanonicalUrlMock },
                    mediaService: {},
                    repositoryFactory: {
                        create: (entity) => ({
                            create: () => {
                                if (entity === 'product') {
                                    return {
                                        id: '1',
                                        parentId: '1',
                                        properties: [],
                                        visibilities: [],
                                        isNew: () => true,
                                    };
                                }

                                return {};
                            },
                            search: searchFunction,
                            searchIds: () => Promise.resolve({ data: [] }),
                            get: async (...args) => {
                                const product = await getFunction(...args);

                                if (product && !product._origin) {
                                    product._origin = {};
                                }

                                if (product && !product.isNew) {
                                    product.isNew = () => false;
                                }

                                if (product && !product.getOrigin) {
                                    product.getOrigin = () => product._origin;
                                }

                                return product;
                            },
                            hasChanges: () => true,
                            save: () => Promise.resolve({}),
                        }),
                    },
                    systemConfigApiService: {
                        getConfig: () =>
                            Promise.resolve({
                                'core.tax.defaultTaxRate': '',
                            }),
                        getValues: () => Promise.resolve(defaultSalesChannelData),
                    },
                    customFieldDataProviderService: {
                        getCustomFieldSets: () => Promise.resolve([]),
                    },
                    entityValidationService: {
                        validate: (entity, customValidator) => {
                            let errors = [];
                            if (customValidator) {
                                errors = customValidator(errors, entity);
                            }

                            return errors.length < 1;
                        },
                    },
                },
                stubs: {
                    'sw-page': {
                        template: `<div class="sw-page">
                            <slot name="smart-bar-actions"></slot>
                            <slot name="language-switch"></slot>
                            <slot name="content">
                                <div class="sw-tabs"></div>
                            </slot>
                            <slot></slot>
                        </div>`,
                    },
                    'sw-product-variant-info': true,
                    'sw-button-group': { template: '<div><slot /></div>' },
                    'sw-button-process': true,
                    'sw-context-button': true,
                    'sw-context-menu-item': true,
                    'sw-language-switch': true,
                    'sw-card-view': {
                        template: '<div class="sw-card-view"><slot></slot></div>',
                    },
                    'sw-language-info': true,
                    'router-view': routedComponent
                        ? {
                              components: { RoutedContent: routedComponent },
                              template: '<slot :Component="$options.components.RoutedContent"/>',
                          }
                        : true,

                    'sw-context-menu-divider': true,
                    'sw-checkbox-field': true,
                    'sw-product-settings-mode': await wrapTestComponent('sw-product-settings-mode', { sync: true }),
                    'sw-loader': true,
                    'sw-tabs': {
                        name: 'sw-tabs',
                        props: {
                            positionIdentifier: {
                                type: String,
                                required: false,
                                default: undefined,
                            },
                        },
                        template: '<div class="sw-tabs"><slot /></div>',
                    },
                    'sw-tabs-item': {
                        name: 'sw-tabs-item',
                        template: '<div class="sw-tabs-item"><slot /></div>',
                        props: ['route', 'title', 'hasError'],
                    },
                    'mt-tabs': {
                        name: 'mt-tabs',
                        props: {
                            defaultItem: {
                                type: String,
                                required: false,
                                default: undefined,
                            },
                            items: {
                                type: Array,
                                required: true,
                            },
                            positionIdentifier: {
                                type: String,
                                required: true,
                            },
                        },
                        template: '<div class="mt-tabs"></div>',
                    },
                    'sw-inheritance-warning': true,
                    'router-link': true,
                    'sw-product-detail': await wrapTestComponent('sw-product-detail'),
                    'sw-extension-component-section': true,
                    'sw-product-clone-modal': true,
                },
            },
            props: {
                productId,
            },
        });
    }

    let wrapper;

    const consoleError = console.error;

    beforeAll(() => {
        console.error = (...args) => {
            const isBaselinedPageDeprecation =
                args[0] === '[Deprecation]' &&
                typeof args[1] === 'string' &&
                args[1].startsWith('sw-product-detail.') &&
                args[1].includes('core deprecation baseline');

            if (!isBaselinedPageDeprecation) {
                consoleError(...args);
            }
        };

        Shopware.Store.unregister('cmsPage');
        Shopware.Store.register({
            id: 'cmsPage',
            actions: {
                resetCmsPageState: () => {},
            },
        });
    });

    afterAll(() => {
        console.error = consoleError;
    });

    async function expectLanguageLoadOnChange(loadsLanguage) {
        wrapper.unmount();
        const getFunction = jest.fn((id) => Promise.resolve({ id, variation: [] }));
        wrapper = await createWrapper(undefined, getFunction);
        await flushPromises();
        const api = Shopware.Store.get('context').api;
        const originalLanguageId = api.languageId;
        const originalLanguage = api.language;
        getFunction.mockClear();

        try {
            wrapper.getComponent('sw-language-switch-stub').vm.$emit('on-change', 'german');
            await flushPromises();

            expect(api.languageId).toBe('german');
            expect(getFunction.mock.calls.map(([id]) => id).includes('german')).toBe(loadsLanguage);
        } finally {
            api.languageId = originalLanguageId;
            api.language = originalLanguage;
        }
    }

    beforeEach(async () => {
        jest.restoreAllMocks();
        jest.spyOn(Shopware.Service('userConfigService'), 'search').mockResolvedValue({ data: {} });
        jest.spyOn(Shopware.Service('userConfigService'), 'upsert').mockResolvedValue();

        wrapper = await createWrapper();

        Shopware.Store.get('swProductDetail').setLengthUnit = jest.fn();
        Shopware.Store.get('swProductDetail').setWeightUnit = jest.fn();
    });

    afterEach(() => {
        if (wrapper) {
            wrapper.unmount();
        }
    });

    it.deprecated('v6.8.0.0')('should show item tabs', async () => {
        await wrapper.setProps({
            productId: '1234',
        });
        const tabItemClassName = [
            '.sw-product-detail__tab-advanced-prices',
            '.sw-product-detail__tab-variants',
            '.sw-product-detail__tab-layout',
            '.sw-product-detail__tab-seo',
            '.sw-product-detail__tab-cross-selling',
            '.sw-product-detail__tab-reviews',
        ];

        await nextTick();

        tabItemClassName.forEach((item) => {
            expect(wrapper.find(item).exists()).toBe(true);
        });
    });

    it('should allow saving and duplicating a product that has not been saved yet', async () => {
        await wrapper.setProps({
            productId: null,
        });

        await wrapper.vm.onDuplicate();

        expect(wrapper.vm.cloning).toBe(true);
    });

    it('requires a download for digital products when external download management is off', async () => {
        Shopware.Store.get('swProductDetail').product = { type: 'digital' };
        Shopware.Store.get('swProductDetail').parentProduct = {};
        Shopware.Store.get('swProductDetail').isDownloadExternallyManaged = false;

        const errors = wrapper.vm.customValidate([], { downloads: [] });

        expect(errors).toHaveLength(1);
        expect(errors[0]).toMatchObject({
            code: 'SW_PRODUCT_DOWNLOADS_EXTERNAL_MANAGEMENT_REQUIRED',
            source: { pointer: '/0/downloads' },
            detail: 'sw-product.detailBase.downloadsExternalManagementRequired',
        });
    });

    it('allows a digital product without downloads when external download management is on', async () => {
        Shopware.Store.get('swProductDetail').product = { type: 'digital' };
        Shopware.Store.get('swProductDetail').parentProduct = {};
        Shopware.Store.get('swProductDetail').isDownloadExternallyManaged = true;

        const errors = wrapper.vm.customValidate([], { downloads: [] });

        expect(errors).toHaveLength(0);
    });

    it('resets external download management when creating a product', async () => {
        const store = Shopware.Store.get('swProductDetail');
        store.isDownloadExternallyManaged = true;

        wrapper.unmount();
        wrapper = await createWrapper(undefined, undefined, null, { routeName: 'sw.product.create.base' });
        await flushPromises();

        expect(store.isDownloadExternallyManaged).toBe(false);
    });

    it.each([
        { downloads: [], expected: true },
        { downloads: [{ id: 'download-id' }], expected: false },
    ])('sets external assignment to $expected when loading an existing product', async ({ downloads, expected }) => {
        const store = Shopware.Store.get('swProductDetail');
        store.isDownloadExternallyManaged = !expected;

        wrapper.unmount();
        wrapper = await createWrapper(undefined, () =>
            Promise.resolve({
                id: 'product-id',
                type: 'digital',
                downloads,
                purchasePrices: [{ currencyId: 'currency-id', gross: 1, net: 1 }],
                variation: [],
            }),
        );
        await flushPromises();

        expect(store.isDownloadExternallyManaged).toBe(expected);
    });

    /**
     * The product detail view rendered before the product loaded and crashed in the media form.
     * @regression
     * @see https://github.com/shopware/shopware/pull/18943
     */
    it('should flag the product as loading before awaiting the measurement units', async () => {
        await wrapper.unmount();
        wrapper = null;

        let resolveSearch;
        Shopware.Service('userConfigService').search.mockReturnValue(
            new Promise((resolve) => {
                resolveSearch = resolve;
            }),
        );

        Shopware.Store.get('swProductDetail').$reset();
        expect(Shopware.Store.get('swProductDetail').loading.product).toBe(false);

        wrapper = await createWrapper();

        expect(Shopware.Store.get('swProductDetail').loading.product).toBe(true);

        resolveSearch({ data: {} });
        await flushPromises();
    });

    it('should not keep the product loading when the measurement units cannot be loaded', async () => {
        await wrapper.unmount();
        wrapper = null;

        Shopware.Service('userConfigService').search.mockImplementation((keys) => {
            if (keys.includes('measurement.preferenceUnits')) {
                return Promise.reject(new Error('Request failed'));
            }

            return Promise.resolve({ data: {} });
        });

        Shopware.Store.get('swProductDetail').$reset();

        wrapper = await createWrapper();
        await flushPromises();

        expect(Shopware.Store.get('swProductDetail').loading.product).toBe(false);
    });

    /**
     * A removed product's detail page still opened instead of redirecting to the product list.
     * @regression
     * @see https://github.com/shopware/shopware/issues/14786
     */
    it('should redirect to product listing when product no longer exists', async () => {
        await wrapper.unmount();

        wrapper = await createWrapper(
            () => Promise.resolve([]),
            () => Promise.resolve(null),
        );

        await wrapper.setProps({
            productId: 'missing-product-id',
        });
        await flushPromises();

        wrapper.vm.createNotificationError = jest.fn();
        wrapper.vm.$router.push.mockClear();

        Shopware.Store.get('swProductDetail').product = {
            id: 'stale-product-id',
            parentId: 'stale-parent-id',
        };
        Shopware.Store.get('swProductDetail').parentProduct = {
            id: 'stale-parent-id',
        };

        await wrapper.vm.loadProduct();
        await nextTick();

        expect(wrapper.vm.createNotificationError).toHaveBeenCalledWith({
            message: 'sw-product.detail.messageProductNotFound',
        });
        expect(wrapper.vm.$router.push).toHaveBeenCalledWith({
            name: 'sw.product.index',
        });
        expect(Shopware.Store.get('swProductDetail').product).toEqual({});
        expect(Shopware.Store.get('swProductDetail').parentProduct).toEqual({});
        expect(wrapper.find('.sw-card-view').exists()).toBe(false);
    });

    it.deprecated('v6.8.0.0')('should render the fallback tabs branch while the major feature flag is inactive', () => {
        const tabs = wrapper.getComponent({ name: 'sw-tabs' });

        expect(tabs.props('positionIdentifier')).toBe('sw-product-detail');
        expect(wrapper.findComponent({ name: 'mt-tabs' }).exists()).toBe(false);
    });

    it.activeFeatureFlags(['v6.8.0.0'])(
        'should render meteor route tabs when the major feature flag is active',
        async () => {
            await flushPromises();

            Shopware.Store.get('swProductDetail').product = { parentId: null };

            await nextTick();

            const tabs = wrapper.getComponent({ name: 'mt-tabs' });
            const items = tabs.props('items');

            expect(tabs.props('positionIdentifier')).toBe('sw-product-detail');
            expect(tabs.props('defaultItem')).toBe('sw.product.detail.base');
            expect(items.map(({ label, name }) => ({ label, name }))).toEqual([
                {
                    label: 'sw-product.detail.tabGeneral',
                    name: 'sw.product.detail.base',
                },
                {
                    label: 'sw-product.detail.tabSpecifications',
                    name: 'sw.product.detail.specifications',
                },
                {
                    label: 'sw-product.detail.tabAdvancedPrices',
                    name: 'sw.product.detail.prices',
                },
                {
                    label: 'sw-product.detail.tabVariation',
                    name: 'sw.product.detail.variants',
                },
                {
                    label: 'sw-product.detail.tabLayout',
                    name: 'sw.product.detail.layout',
                },
                {
                    label: 'sw-product.detail.tabSeo',
                    name: 'sw.product.detail.seo',
                },
                {
                    label: 'sw-product.detail.tabCrossSelling',
                    name: 'sw.product.detail.crossSelling',
                },
                {
                    label: 'sw-product.detail.tabReviews',
                    name: 'sw.product.detail.reviews',
                },
            ]);
            expect(wrapper.findComponent({ name: 'sw-tabs' }).exists()).toBe(false);
            expect(wrapper.find('.sw-product-detail__tab-general').exists()).toBe(false);
        },
    );

    it.activeFeatureFlags(['v6.8.0.0'])('should show the layout meteor tab for variant products', async () => {
        await flushPromises();

        Shopware.Store.get('swProductDetail').product = { parentId: 'parent-id' };

        await nextTick();

        const tabNames = wrapper
            .getComponent({ name: 'mt-tabs' })
            .props('items')
            .map((item) => item.name);

        expect(tabNames).toContain('sw.product.detail.prices');
        expect(tabNames).toContain('sw.product.detail.layout');
        expect(tabNames).toContain('sw.product.detail.seo');
        expect(tabNames).not.toContain('sw.product.detail.variants');
    });

    it.activeFeatureFlags(['v6.8.0.0'])('should navigate when a meteor route tab is selected', async () => {
        const routerPush = jest.fn();

        wrapper.unmount();
        wrapper = await createWrapper(undefined, undefined, '1234', { routerPush });
        await flushPromises();

        Shopware.Store.get('swProductDetail').product = { parentId: null };

        await nextTick();

        const pricesTab = wrapper
            .getComponent({ name: 'mt-tabs' })
            .props('items')
            .find((item) => item.name === 'sw.product.detail.prices');

        pricesTab.onClick();

        expect(routerPush).toHaveBeenCalledWith({
            name: 'sw.product.detail.prices',
            params: { id: '1234' },
        });
    });

    /**
     * The advanced mode switch is gone, so a stored advanced mode setting that is off must not hide anything.
     * @regression
     * @see https://github.com/shopware/shopware/issues/14272
     * @deprecated tag:v6.8.0 - Test will be removed together with the `advancedModeSetting` store state.
     */
    it.deprecated('v6.8.0.0')('shows all tabs although the stored advanced mode setting is off', async () => {
        Shopware.Store.get('swProductDetail').product = { parentId: '' };
        await wrapper.setProps({
            productId: '1234',
        });

        Shopware.Store.get('swProductDetail').advancedModeSetting = {
            value: { advancedMode: { enabled: false } },
        };
        await nextTick();

        [
            '.sw-product-detail__tab-advanced-prices',
            '.sw-product-detail__tab-variants',
            '.sw-product-detail__tab-layout',
            '.sw-product-detail__tab-seo',
            '.sw-product-detail__tab-cross-selling',
            '.sw-product-detail__tab-reviews',
        ].forEach((item) => {
            expect(wrapper.get(item).attributes().style).toBeFalsy();
        });
    });

    /**
     * @characterization
     * @deprecated tag:v6.8.0 - Test will be removed together with `modeSettings`, `showModeSetting` and `advanceModeEnabled`.
     */
    it.deprecated('v6.8.0.0')('reports `modeSettings`, `showModeSetting` and `advanceModeEnabled` as deprecated', () => {
        /* eslint-disable sw-test-rules/no-vm-access -- reading the deprecated computeds directly is what reports them */
        expect(wrapper.vm.modeSettings).toEqual(Shopware.Store.get('swProductDetail').modeSettings);
        expect(wrapper.vm.showModeSetting).toBe(Shopware.Store.get('swProductDetail').showModeSetting);
        expect(wrapper.vm.advanceModeEnabled).toBe(Shopware.Store.get('swProductDetail').advanceModeEnabled);
        /* eslint-enable sw-test-rules/no-vm-access */

        expect(deprecations).toHaveTriggered(
            'sw-product-detail.modeSettings is deprecated. Will be removed without replacement.',
        );
        expect(deprecations).toHaveTriggered(
            'sw-product-detail.showModeSetting is deprecated. Will be removed without replacement.',
        );
        expect(deprecations).toHaveTriggered(
            'sw-product-detail.advanceModeEnabled is deprecated. Will be removed without replacement.',
        );
    });

    describe('core use of the deprecated tab members', () => {
        afterEach(() => {
            Shopware.Component.getOverrideRegistry().delete('sw-product-detail');
        });

        /**
         * @characterization
         * @deprecated tag:v6.8.0 - Test will be removed together with `showModeSetting`.
         */
        it.deprecated('v6.8.0.0')('hides the tabs that an override of `showModeSetting` hides', async () => {
            Shopware.Component.override('sw-product-detail', {
                computed: {
                    showModeSetting() {
                        return false;
                    },
                },
            });

            wrapper.unmount();
            wrapper = await createWrapper();
            await flushPromises();

            [
                '.sw-product-detail__tab-advanced-prices',
                '.sw-product-detail__tab-variants',
                '.sw-product-detail__tab-layout',
                '.sw-product-detail__tab-seo',
                '.sw-product-detail__tab-cross-selling',
                '.sw-product-detail__tab-reviews',
            ].forEach((item) => {
                expect(wrapper.get(item).attributes().style).toBe('display: none;');
            });
            expect(wrapper.get('.sw-product-detail__tab-general').attributes().style).toBeFalsy();
        });
    });

    it.deprecated('v6.8.0.0')('should show Advance mode setting on the variant product page', async () => {
        await flushPromises();
        Shopware.Store.get('swProductDetail').product = {
            ...Shopware.Store.get('swProductDetail').product,
            parentId: 'parent-id',
        };

        await wrapper.setProps({
            productId: '1234',
        });

        const contextButton = wrapper.find('.sw-product-settings-mode');
        expect(contextButton.exists()).toBeFalsy();

        const visibleTabItem = [
            '.sw-product-detail__tab-layout',
            '.sw-product-detail__tab-seo',
            '.sw-product-detail__tab-cross-selling',
            '.sw-product-detail__tab-reviews',
        ];

        const invisibleTabItem = ['.sw-product-detail__tab-variants'];

        visibleTabItem.forEach((item) => {
            expect(wrapper.find(item).attributes().style).toBeFalsy();
        });

        invisibleTabItem.forEach((item) => {
            expect(wrapper.find(item).attributes().style).toBe('display: none;');
        });
    });

    it('should always show the correct menu, even with the defaults not matching the userConfig', async () => {
        const keys = ['general_information', 'prices', 'deliverability'];
        const mockKey = 'mock_key_without_result';
        const settings = [...keys].map((key) => {
            return {
                enabled: false,
                key,
                label: key,
                name: 'general',
            };
        });
        await flushPromises();

        settings.forEach((entry) => {
            expect(entry.enabled).toBe(!keys.includes(entry.key));
        });

        keys.forEach((key) => {
            expect(settings.some((entry) => entry.key === key)).toBe(true);
        });

        expect(settings.some((entry) => entry.key === mockKey)).toBeFalsy();
    });

    // @deprecated tag:v6.8.0 - The test will be removed with the legacy purchase price handling.
    it.deprecated('v6.8.0.0')('should set purchasePrices to default value when given purchasePrices are empty', async () => {
        await flushPromises();
        wrapper.unmount();
        wrapper = await createWrapper(() =>
            Promise.resolve([
                {
                    id: '123',
                    name: 'EUR',
                },
            ]),
        );

        await flushPromises();
        await nextTick();

        expect(Shopware.Store.get('swProductDetail').product.purchasePrices).toStrictEqual([
            {
                currencyId: undefined,
                gross: 0,
                net: 0,
                linked: true,
            },
        ]);
    });

    it('should validate and clear listPrices/regulationPrices on save', async () => {
        wrapper.vm.getCmsPageOverrides = jest.fn(() => {
            return null;
        });
        Shopware.Store.get('swProductDetail').product.isNew = jest.fn(() => {
            return false;
        });
        Shopware.Store.get('swProductDetail').product.prices = [];
        Shopware.Store.get('swProductDetail').product.price = [
            {
                currencyId: undefined,
                linked: true,
                gross: 100,
                net: 84.034,
                listPrice: {
                    currencyId: undefined,
                    linked: true,
                    gross: 0,
                    net: 0,
                },
                regulationPrice: {
                    currencyId: undefined,
                    linked: true,
                    gross: 0,
                    net: 0,
                },
            },
        ];

        wrapper.vm.onSave();

        expect(Shopware.Store.get('swProductDetail').product.price).toStrictEqual([
            {
                currencyId: undefined,
                gross: 100,
                net: 84.034,
                linked: true,
                listPrice: null,
                regulationPrice: null,
            },
        ]);
        await flushPromises();
    });

    it('should show correct config when there is system config data', async () => {
        await flushPromises();
        await wrapper.unmount();

        wrapper = await createWrapper(
            () => {
                return Promise.resolve([
                    {
                        id: '98432def39fc4624b33213a56b8c944d',
                        name: 'Headless',
                    },
                ]);
            },
            undefined,
            null,
        );

        await flushPromises();
        await flushPromises();
        expect(Shopware.Store.get('swProductDetail').product.visibilities).toHaveLength(1);
    });

    /**
     * New products only received the first 25 default sales channels.
     * @regression
     * @see https://github.com/shopware/shopware/pull/22254
     */
    it('should request every default sales channel by id', async () => {
        await flushPromises();
        await wrapper.unmount();

        const searchedCriteria = [];

        wrapper = await createWrapper(
            (criteria) => {
                searchedCriteria.push(criteria);

                return Promise.resolve([
                    {
                        id: '98432def39fc4624b33213a56b8c944d',
                        name: 'Headless',
                    },
                ]);
            },
            undefined,
            null,
        );

        await flushPromises();
        await flushPromises();

        const salesChannelCriteria = searchedCriteria.find((criteria) =>
            criteria.ids.includes('98432def39fc4624b33213a56b8c944d'),
        );

        expect(salesChannelCriteria).toBeDefined();
        expect(salesChannelCriteria.limit).toBeNull();
    });

    it('should run custom validation service and handle errors', async () => {
        wrapper.vm.getCmsPageOverrides = jest.fn(() => {
            return null;
        });
        Shopware.Store.get('swProductDetail').product = {
            isNew: jest.fn(() => true),
            prices: [],
            price: [
                {
                    currencyId: undefined,
                    linked: true,
                    gross: 100,
                    net: 84.034,
                    listPrice: {
                        currencyId: undefined,
                        linked: true,
                        gross: 0,
                        net: 0,
                    },
                    regulationPrice: {
                        currencyId: undefined,
                        linked: true,
                        gross: 0,
                        net: 0,
                    },
                },
            ],
        };

        // make it a download product which requires downloads
        if (!Shopware.Feature.isActive('v6.8.0.0')) {
            Shopware.Store.get('swProductDetail').creationStates = 'is-download';
        }

        Shopware.Store.get('swProductDetail').creationType = 'digital';
        Shopware.Store.get('swProductDetail').isDownloadExternallyManaged = false;

        wrapper.vm.saveProduct = jest.fn(() => {
            return Promise.resolve();
        });
        wrapper.vm.onSave();

        // save shouldn't finish successfully (nothing should be sent to the server - no saveProduct call)
        expect(wrapper.vm.saveProduct.mock.calls).toHaveLength(0);
        await flushPromises();
    });

    it('saves a new digital product without downloads when external download management is on', async () => {
        const store = Shopware.Store.get('swProductDetail');
        store.product = {
            isNew: () => true,
            downloads: [],
            prices: [],
            price: [],
        };
        store.creationType = 'digital';
        store.isDownloadExternallyManaged = true;
        wrapper.vm.saveProduct = jest.fn().mockResolvedValue('success');

        await wrapper.vm.onSave();

        expect(wrapper.vm.saveProduct).toHaveBeenCalledTimes(1);
    });

    it('should initialize with default units when no preferences exist', async () => {
        await wrapper.vm.initProductMeasurementUnits();

        expect(wrapper.vm.previousLengthUnit).toBe('mm');
        expect(wrapper.vm.previousWeightUnit).toBe('kg');
        expect(Shopware.Store.get('swProductDetail').setLengthUnit).toHaveBeenCalledWith('mm');
        expect(Shopware.Store.get('swProductDetail').setWeightUnit).toHaveBeenCalledWith('kg');
    });

    it('should initialize with preferred units when they exist', async () => {
        const preferredUnits = {
            length: 'cm',
            weight: 'g',
        };

        Shopware.Service('userConfigService').search.mockResolvedValue({
            data: {
                'measurement.preferenceUnits': preferredUnits,
            },
        });

        await wrapper.vm.initProductMeasurementUnits();

        expect(wrapper.vm.previousLengthUnit).toBe('cm');
        expect(wrapper.vm.previousWeightUnit).toBe('g');
        expect(Shopware.Store.get('swProductDetail').setLengthUnit).toHaveBeenCalledWith('cm');
        expect(Shopware.Store.get('swProductDetail').setWeightUnit).toHaveBeenCalledWith('g');
    });

    it('should initialize with default units when the preferences cannot be loaded', async () => {
        Shopware.Service('userConfigService').search.mockRejectedValue(new Error('Request failed'));

        await wrapper.vm.initProductMeasurementUnits();

        expect(wrapper.vm.previousLengthUnit).toBe('mm');
        expect(wrapper.vm.previousWeightUnit).toBe('kg');
        expect(Shopware.Store.get('swProductDetail').setLengthUnit).toHaveBeenCalledWith('mm');
        expect(Shopware.Store.get('swProductDetail').setWeightUnit).toHaveBeenCalledWith('kg');
    });

    it('should save preferences only when units have changed', async () => {
        await wrapper.setData({
            previousLengthUnit: 'cm',
            previousWeightUnit: 'kg',
        });

        await wrapper.vm.saveProduct();

        expect(Shopware.Service('userConfigService').upsert).toHaveBeenCalled();
        expect(wrapper.vm.previousLengthUnit).toBe('mm');
        expect(wrapper.vm.previousWeightUnit).toBe('kg');
    });

    it('should not save preferences when units have not changed', async () => {
        await wrapper.setData({
            previousLengthUnit: 'mm',
            previousWeightUnit: 'kg',
        });

        await wrapper.vm.saveProduct();

        expect(Shopware.Service('userConfigService').upsert).not.toHaveBeenCalled();
        expect(wrapper.vm.previousLengthUnit).toBe('mm');
        expect(wrapper.vm.previousWeightUnit).toBe('kg');
    });

    it('should handle errors when saving preferences', async () => {
        await wrapper.setData({
            previousLengthUnit: 'cm',
            previousWeightUnit: 'kg',
        });

        Shopware.Service('userConfigService').upsert.mockRejectedValue(new Error('Save failed'));

        await wrapper.vm.saveProduct();

        expect(Shopware.Service('userConfigService').upsert).toHaveBeenCalled();
        // Previous units should not be updated on error
        expect(wrapper.vm.previousLengthUnit).toBe('cm');
        expect(wrapper.vm.previousWeightUnit).toBe('kg');
    });

    /* eslint-disable sw-test-rules/no-vm-access -- save, duplicate and the language switch are only reachable through the stubbed smart bar */
    describe('saving queued variant document updates', () => {
        const operation = { mediaId: 'media-id', title: 'Manual', changes: { title: 'Guide' } };
        let sync;

        beforeAll(() => {
            Shopware.Service().register('productDocumentVariantService', () => ({ sync: () => Promise.resolve([]) }));
        });

        beforeEach(async () => {
            wrapper.unmount();
            wrapper = await createWrapper(undefined, () => Promise.resolve({ id: 'product-id', variation: [] }));
            await flushPromises();
            wrapper.vm.createNotificationError = jest.fn();
            sync = jest.spyOn(Shopware.Service('productDocumentVariantService'), 'sync').mockResolvedValue([]);
            Shopware.Store.get('swProductDetail').documentVariantOperations = { 'document-id': operation };
            Shopware.Store.get('swProductDetail').product.prices = [];
        });

        it('sends the queued operations for the saved product in its language after the product save', async () => {
            await wrapper.vm.saveProduct();

            expect(sync).toHaveBeenCalledWith('product-id', [operation], false, wrapper.vm.productApiContext.languageId);
            expect(Shopware.Store.get('swProductDetail').documentVariantOperations).toEqual({});
        });

        it('sends the queued operations when the product itself has no changes', async () => {
            jest.spyOn(wrapper.vm.productRepository, 'hasChanges').mockReturnValue(false);

            const response = await wrapper.vm.saveProduct();

            expect(response).toBe('empty');
            expect(sync).toHaveBeenCalledWith('product-id', [operation], false, expect.anything());
            expect(Shopware.Store.get('swProductDetail').documentVariantOperations).toEqual({});
        });

        it('sends the operations to the saved product when another product is loaded before they are sent', async () => {
            const saveDocumentVariants = wrapper.vm.getDocumentVariantsSaver();
            Shopware.Store.get('swProductDetail').product = { id: 'other-product' };

            await saveDocumentVariants();

            expect(sync).toHaveBeenCalledWith('product-id', [operation], false, expect.anything());
        });

        it('keeps the queued operations and shows an error when the variant update fails', async () => {
            sync.mockRejectedValue(new Error('Request failed'));

            await wrapper.vm.getDocumentVariantsSaver()();

            expect(wrapper.vm.createNotificationError).toHaveBeenCalledWith({
                message: 'sw-product.documentForm.errorSaveVariants',
            });
            expect(Shopware.Store.get('swProductDetail').documentVariantOperations).toEqual({ 'document-id': operation });
        });

        it('sends nothing when no operation is queued', async () => {
            Shopware.Store.get('swProductDetail').documentVariantOperations = {};

            await wrapper.vm.saveProduct();

            expect(sync).not.toHaveBeenCalled();
        });

        it('asks before a language switch while variant updates are queued', () => {
            jest.spyOn(wrapper.vm.productRepository, 'hasChanges').mockReturnValue(false);

            expect(wrapper.vm.abortOnLanguageChange()).toBe(true);

            Shopware.Store.get('swProductDetail').documentVariantOperations = {};

            expect(wrapper.vm.abortOnLanguageChange()).toBe(false);
        });

        /**
         * Variant document updates ran out of step with the product save.
         * @regression
         * @see https://github.com/shopware/shopware/pull/23269
         */
        describe('save and duplicate', () => {
            /**
             * Save & duplicate updated the variants' documents before the product was saved.
             * @regression
             */
            it('saves the product with the queued operations before it is duplicated', async () => {
                sync.mockImplementation(() => {
                    expect(wrapper.vm.cloning).toBe(false);
                    return Promise.resolve([]);
                });

                await wrapper.vm.onDuplicate();
                await flushPromises();

                expect(sync).toHaveBeenCalledWith('product-id', [operation], false, expect.anything());
                expect(wrapper.vm.cloning).toBe(true);
            });

            /**
             * Variant documents were updated even when the product save failed.
             * @regression
             */
            it('does not duplicate the product when its save fails', async () => {
                jest.spyOn(wrapper.vm.productRepository, 'hasChanges').mockReturnValue(true);
                jest.spyOn(wrapper.vm.syncRepository, 'save').mockRejectedValue(new Error('Save failed'));

                await wrapper.vm.onDuplicate();
                await flushPromises();

                expect(sync).not.toHaveBeenCalled();
                expect(wrapper.vm.cloning).toBe(false);
                expect(Shopware.Store.get('swProductDetail').documentVariantOperations).toEqual({
                    'document-id': operation,
                });
            });
        });

        it('duplicates the product right away when no operation is queued', () => {
            Shopware.Store.get('swProductDetail').documentVariantOperations = {};

            wrapper.vm.onDuplicate();

            expect(sync).not.toHaveBeenCalled();
            expect(wrapper.vm.cloning).toBe(true);
        });

        it('discards the queued operations when a product is loaded', async () => {
            await wrapper.vm.loadProduct();

            expect(Shopware.Store.get('swProductDetail').documentVariantOperations).toEqual({});
        });
    });
    /* eslint-enable sw-test-rules/no-vm-access */

    describe('saving SEO URLs', () => {
        async function saveWithSeoUrl({ foreignKey = 'product-id', seoPathInfo, isModified }) {
            updateCanonicalUrlMock.mockClear();

            wrapper.unmount();
            wrapper = await createWrapper(undefined, () => Promise.resolve({ id: 'product-id', variation: [] }));
            await flushPromises();

            const original = {
                id: 'sc',
                foreignKey,
                salesChannelId: 'sc',
                languageId: 'lang',
                seoPathInfo: 'Custom/Path',
                isModified,
            };
            const seoStore = Shopware.Store.get('swSeoUrl');
            seoStore.originalSeoUrls = [original];
            seoStore.seoUrlCollection = [{ ...original, seoPathInfo }];

            // eslint-disable-next-line sw-test-rules/no-vm-access -- the save button sits inside the stubbed sw-button-group
            await wrapper.vm.saveProduct();
        }

        afterEach(() => {
            const seoStore = Shopware.Store.get('swSeoUrl');
            seoStore.originalSeoUrls = [];
            seoStore.seoUrlCollection = null;
        });

        it.each([
            { state: 'cleared', seoPathInfo: '', originalIsModified: true, isModified: false },
            { state: 'whitespace-only', seoPathInfo: '  ', originalIsModified: true, isModified: false },
            { state: 'edited', seoPathInfo: 'New/Path', originalIsModified: false, isModified: true },
        ])(
            'should send a $state SEO URL with isModified=$isModified',
            async ({ seoPathInfo, originalIsModified, isModified }) => {
                await saveWithSeoUrl({ seoPathInfo, isModified: originalIsModified });

                expect(updateCanonicalUrlMock).toHaveBeenCalledTimes(1);
                expect(updateCanonicalUrlMock).toHaveBeenCalledWith(
                    expect.objectContaining({ id: 'sc', seoPathInfo, isModified }),
                    'lang',
                );
            },
        );

        it('should not send SEO URLs left over from another product', async () => {
            await saveWithSeoUrl({ foreignKey: 'other-product-id', seoPathInfo: '', isModified: true });

            expect(updateCanonicalUrlMock).not.toHaveBeenCalled();
        });
    });

    it('should set isSaveSuccessful to true when no SEO promises exist', () => {
        wrapper.vm.loadProduct = jest.fn();

        wrapper.vm.updateSeoPromises = [];

        wrapper.vm.onSaveFinished('success');

        expect(wrapper.vm.isSaveSuccessful).toBe(true);
        expect(wrapper.vm.loadProduct).not.toHaveBeenCalled();
    });

    it.each(['success', 'empty'])(
        'emits save success without repeating document Apply notifications for "%s"',
        async (response) => {
            const notificationSpy = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
            wrapper.vm.loadProduct = jest.fn();
            wrapper.vm.updateSeoPromises = [];
            Shopware.Utils.EventBus.emit = jest.fn();

            wrapper.vm.onSaveFinished(response);
            await flushPromises();

            expect(Shopware.Utils.EventBus.emit).toHaveBeenCalledWith('sw-product-detail-save-success');
            expect(notificationSpy).not.toHaveBeenCalledWith(
                expect.objectContaining({ variant: 'success', message: 'sw-product.documentForm.applySuccess' }),
            );
        },
    );

    it('should not announce a save that failed', async () => {
        const notificationSpy = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
        wrapper.vm.loadProduct = jest.fn();
        wrapper.vm.createNotificationError = jest.fn();
        wrapper.vm.updateSeoPromises = [];
        Shopware.Utils.EventBus.emit = jest.fn();

        wrapper.vm.onSaveFinished({ response: { data: { errors: [{ detail: 'nope' }] } } });
        await flushPromises();

        expect(Shopware.Utils.EventBus.emit).not.toHaveBeenCalledWith('sw-product-detail-save-success');
        expect(notificationSpy).not.toHaveBeenCalledWith(expect.objectContaining({ variant: 'success' }));
    });

    it.deprecated('v6.8.0.0')('still loads the content language when the language changes', async () => {
        await expectLanguageLoadOnChange(true);
    });

    it.activeFeatureFlags(['v6.8.0.0'])(
        'leaves loading the content language to the language service when the language changes',
        async () => {
            await expectLanguageLoadOnChange(false);
        },
    );

    it.deprecated('v6.8.0.0')(
        'keeps the deprecated loadLanguage setting the content language until the 6.8 major',
        async () => {
            wrapper.unmount();
            wrapper = await createWrapper(undefined, (id) => Promise.resolve({ id, variation: [] }));
            await flushPromises();
            const api = Shopware.Store.get('context').api;
            const originalLanguageId = api.languageId;
            const originalLanguage = api.language;

            try {
                api.languageId = 'german';
                // eslint-disable-next-line sw-test-rules/no-vm-access -- extensions may still call the deprecated loadLanguage()
                await wrapper.vm.loadLanguage('german');

                expect(api.language).toEqual(expect.objectContaining({ id: 'german' }));
                expect(deprecations).toHaveTriggered('sw-product-detail.loadLanguage() is deprecated');
                expect(deprecations).toHaveTriggered('sw-product-detail.languageCriteria is deprecated');
            } finally {
                api.languageId = originalLanguageId;
                api.language = originalLanguage;
            }
        },
    );

    it.deprecated('v6.8.0.0')(
        'keeps the content language when the deprecated loadLanguage resolves after another switch',
        async () => {
            wrapper.unmount();
            wrapper = await createWrapper(undefined, (id) => Promise.resolve({ id, variation: [] }));
            await flushPromises();
            const api = Shopware.Store.get('context').api;
            const originalLanguage = api.language;

            try {
                // eslint-disable-next-line sw-test-rules/no-vm-access -- extensions may still call the deprecated loadLanguage()
                await wrapper.vm.loadLanguage('german');

                expect(api.language).toBe(originalLanguage);
                expect(deprecations).toHaveTriggered('sw-product-detail.loadLanguage() is deprecated');
                expect(deprecations).toHaveTriggered('sw-product-detail.languageCriteria is deprecated');
            } finally {
                api.language = originalLanguage;
            }
        },
    );

    it.deprecated('v6.8.0.0')('keeps the deprecated languageCriteria loading the locale until the 6.8 major', async () => {
        // eslint-disable-next-line sw-test-rules/no-vm-access -- languageCriteria is deprecated and no longer used by the page
        const criteria = wrapper.vm.languageCriteria;

        expect(criteria.getAssociation('locale')).toBeDefined();
        expect(criteria.totalCountMode).toBe(0);
        expect(deprecations).toHaveTriggered('sw-product-detail.languageCriteria is deprecated');
    });

    it('should handle success response correctly', async () => {
        wrapper.vm.updateSeoPromises = [Promise.resolve()];
        Shopware.Store.get('swProductDetail').setLoading = jest.fn();
        jest.spyOn(Shopware.Store.get('error'), 'resetApiErrors');
        wrapper.vm.loadProduct = jest.fn();

        Shopware.Utils.EventBus.emit = jest.fn();

        wrapper.vm.onSaveFinished('success');

        expect(Shopware.Store.get('swProductDetail').setLoading).toHaveBeenCalledWith(['product', true]);

        await flushPromises();

        expect(Shopware.Utils.EventBus.emit).toHaveBeenCalledWith('sw-product-detail-save-finish');
        expect(wrapper.vm.isSaveSuccessful).toBe(true);
        expect(Shopware.Store.get('error').resetApiErrors).toHaveBeenCalled();
        expect(Shopware.Store.get('swProductDetail').setLoading).toHaveBeenCalledWith(['product', false]);
        expect(wrapper.vm.loadProduct).toHaveBeenCalled();
    });

    it.each(['success', 'empty'])(
        'should discard the api errors of the previous save when the save finished with "%s"',
        async (response) => {
            wrapper.vm.loadProduct = jest.fn();
            wrapper.vm.updateSeoPromises = [];

            Shopware.Store.get('error').addApiError({
                expression: 'product.1234.guaranteeMonths',
                error: {
                    code: 'INVALID_GARAN_GUARANTEE_MONTHS',
                    detail: 'The GARAN guarantee duration must be empty or a half-year value between 30 and 600 months.',
                },
            });

            wrapper.vm.onSaveFinished(response);
            await flushPromises();

            expect(wrapper.vm.isSaveSuccessful).toBe(true);
            expect(Shopware.Store.get('error').api).toEqual({});
        },
    );

    it('should keep the api errors when the save failed', async () => {
        wrapper.vm.loadProduct = jest.fn();
        wrapper.vm.createNotificationError = jest.fn();
        wrapper.vm.updateSeoPromises = [];

        Shopware.Store.get('error').addApiError({
            expression: 'product.1234.guaranteeMonths',
            error: {
                code: 'INVALID_GARAN_GUARANTEE_MONTHS',
                detail: 'The GARAN guarantee duration must be empty or a half-year value between 30 and 600 months.',
            },
        });

        wrapper.vm.onSaveFinished({ response: { data: { errors: [{ detail: 'nope' }] } } });
        await flushPromises();

        expect(wrapper.vm.isSaveSuccessful).toBe(false);
        expect(Shopware.Store.get('error').api.product['1234'].guaranteeMonths).toBeDefined();
    });

    it('should handle duplicate product number error correctly', async () => {
        wrapper.vm.updateSeoPromises = [Promise.resolve()];
        wrapper.vm.isSaveSuccessful = false;
        wrapper.vm.loadProduct = jest.fn();
        wrapper.vm.createNotificationError = jest.fn();

        Shopware.Utils.EventBus.emit = jest.fn();

        const duplicateErrorResponse = {
            response: {
                data: {
                    errors: [
                        {
                            code: 'CONTENT__DUPLICATE_PRODUCT_NUMBER',
                            meta: {
                                parameters: {
                                    number: 'SW-123',
                                },
                            },
                        },
                    ],
                },
            },
        };

        wrapper.vm.onSaveFinished(duplicateErrorResponse);

        await flushPromises();

        expect(wrapper.vm.createNotificationError).toHaveBeenCalledWith({
            title: 'global.default.error',
            message: 'sw-product.notification.notificationSaveErrorProductNoAlreadyExists',
        });
        expect(wrapper.vm.isSaveSuccessful).toBe(false);
        expect(wrapper.vm.loadProduct).not.toHaveBeenCalled();
    });

    /**
     * Saving a product with a duplicate number loaded endlessly without an error.
     * @regression
     * @see https://github.com/shopware/shopware/issues/11453
     */
    it('should handle duplicate product number error when seo promises are empty', async () => {
        wrapper.vm.updateSeoPromises = [];
        wrapper.vm.isSaveSuccessful = false;
        wrapper.vm.loadProduct = jest.fn();
        wrapper.vm.createNotificationError = jest.fn();

        const duplicateErrorResponse = {
            response: {
                data: {
                    errors: [
                        {
                            code: 'CONTENT__DUPLICATE_PRODUCT_NUMBER',
                            meta: {
                                parameters: {
                                    number: 'SW-123',
                                },
                            },
                        },
                    ],
                },
            },
        };

        wrapper.vm.onSaveFinished(duplicateErrorResponse);

        await flushPromises();

        expect(wrapper.vm.createNotificationError).toHaveBeenCalledWith({
            title: 'global.default.error',
            message: 'sw-product.notification.notificationSaveErrorProductNoAlreadyExists',
        });
        expect(wrapper.vm.isSaveSuccessful).toBe(false);
        expect(wrapper.vm.loadProduct).not.toHaveBeenCalled();
    });

    it('should handle generic error with detail correctly', async () => {
        wrapper.vm.createNotificationError = jest.fn();
        wrapper.vm.loadProduct = jest.fn();
        wrapper.vm.updateSeoPromises = [Promise.resolve()];
        const errorResponse = {
            response: {
                data: {
                    errors: [
                        {
                            detail: 'Custom error message',
                        },
                    ],
                },
            },
        };

        wrapper.vm.onSaveFinished(errorResponse);

        await flushPromises();

        expect(wrapper.vm.createNotificationError).toHaveBeenCalledWith({
            title: 'global.default.error',
            message: 'Custom error message',
        });
        expect(wrapper.vm.isSaveSuccessful).toBe(false);
        expect(wrapper.vm.loadProduct).not.toHaveBeenCalled();
    });

    it('should handle SEO promise rejection correctly', async () => {
        const rejectedPromise = Promise.reject(new Error('SEO error'));
        wrapper.vm.updateSeoPromises = [rejectedPromise];
        Shopware.Store.get('swProductDetail').setLoading = jest.fn();
        wrapper.vm.loadProduct = jest.fn();

        wrapper.vm.onSaveFinished('success');

        await flushPromises();

        expect(Shopware.Store.get('swProductDetail').setLoading).toHaveBeenCalledWith(['product', false]);
        expect(wrapper.vm.loadProduct).toHaveBeenCalled();
    });

    /**
     * Clearing a translated product name failed validation instead of falling back to the parent language.
     * @regression
     * @see https://github.com/shopware/shopware/issues/9909
     */
    it('should not validate fields when language is inherited', async () => {
        const spyValidationService = jest.spyOn(wrapper.vm.entityValidationService, 'validate');

        wrapper.vm.getCmsPageOverrides = jest.fn(() => {
            return null;
        });
        Shopware.Store.get('swProductDetail').product.isNew = jest.fn(() => {
            return false;
        });
        Shopware.Store.get('swProductDetail').product.prices = [];
        Shopware.Store.get('swProductDetail').product.price = [
            {
                currencyId: undefined,
                linked: true,
                gross: 100,
                net: 84.034,
                listPrice: {
                    currencyId: undefined,
                    linked: true,
                    gross: 0,
                    net: 0,
                },
                regulationPrice: {
                    currencyId: undefined,
                    linked: true,
                    gross: 0,
                    net: 0,
                },
            },
        ];

        wrapper.vm.saveProduct = jest.fn(() => {
            return Promise.resolve();
        });

        Shopware.Store.get('swProductDetail').product.getEntityName = () => 'product';
        Shopware.EntityDefinition.get = () => ({
            properties: {
                name: {
                    type: 'string',
                    flags: {
                        required: true,
                    },
                },
            },
        });

        Shopware.Store.get('context').api.language = {
            id: '1a2b3c',
            parentId: 'd4e5f6',
        };

        Shopware.Store.get('swProductDetail').product.name = null;

        await wrapper.vm.onSave();

        expect(wrapper.vm.ignoreFieldsValidation).toContain('name');
        expect(spyValidationService).toHaveBeenCalledWith(
            Shopware.Store.get('swProductDetail').product,
            expect.anything(),
            expect.arrayContaining(['name']),
        );
    });

    it('should validate fields when language is not inherited', async () => {
        const spyValidationService = jest.spyOn(wrapper.vm.entityValidationService, 'validate');

        wrapper.vm.getCmsPageOverrides = jest.fn(() => {
            return null;
        });
        Shopware.Store.get('swProductDetail').product.isNew = jest.fn(() => {
            return false;
        });
        Shopware.Store.get('swProductDetail').product.prices = [];
        Shopware.Store.get('swProductDetail').product.price = [
            {
                currencyId: undefined,
                linked: true,
                gross: 100,
                net: 84.034,
                listPrice: {
                    currencyId: undefined,
                    linked: true,
                    gross: 0,
                    net: 0,
                },
                regulationPrice: {
                    currencyId: undefined,
                    linked: true,
                    gross: 0,
                    net: 0,
                },
            },
        ];

        wrapper.vm.saveProduct = jest.fn(() => {
            return Promise.resolve();
        });

        Shopware.Store.get('swProductDetail').product.getEntityName = () => 'product';
        Shopware.EntityDefinition.get = () => ({
            properties: {
                name: {
                    type: 'string',
                    flags: {
                        required: true,
                    },
                },
            },
        });

        Shopware.Store.get('context').api.language = {
            id: '1a2b3c',
            parentId: null,
        };

        Shopware.Store.get('swProductDetail').product.name = null;

        await wrapper.vm.onSave();

        expect(wrapper.vm.ignoreFieldsValidation).not.toContain('name');
        expect(spyValidationService).toHaveBeenCalledWith(
            Shopware.Store.get('swProductDetail').product,
            expect.anything(),
            [],
        );
    });

    /**
     * Variants with no purchase price could not be saved after breaking inheritance.
     * @regression
     * @see https://github.com/shopware/shopware/issues/11737
     */
    describe('missing purchase price', () => {
        /** @regression */
        // @deprecated tag:v6.8.0 - The test will be removed with the legacy purchase price handling.
        it.deprecated('v6.8.0.0')('should handle the purchase price if its not set', async () => {
            wrapper = await createWrapper(
                () => Promise.resolve([]),
                () =>
                    Promise.resolve({
                        id: 'test',
                    }),
            );

            await wrapper.setProps({
                productId: '1234',
            });

            await wrapper.vm.loadProduct();
            await flushPromises();

            expect(Shopware.Store.get('swProductDetail').product.id).toBe('test');
            expect(Shopware.Store.get('swProductDetail').product.purchasePrices).toEqual([
                { currencyId: undefined, net: 0, linked: true, gross: 0 },
            ]);
            expect(Shopware.Store.get('swProductDetail').product._origin.purchasePrices).toEqual(
                Shopware.Store.get('swProductDetail').product.purchasePrices,
            );
        });

        /** @regression */
        // @deprecated tag:v6.8.0 - The test will be removed with the legacy purchase price handling.
        it.deprecated('v6.8.0.0')('should handle the purchase price if its null', async () => {
            wrapper = await createWrapper(
                () => Promise.resolve([]),
                () =>
                    Promise.resolve({
                        id: 'test',
                        purchasePrices: null,
                    }),
            );

            await wrapper.setProps({
                productId: '1234',
            });

            await wrapper.vm.loadProduct();
            await flushPromises();

            expect(Shopware.Store.get('swProductDetail').product.id).toBe('test');
            expect(Shopware.Store.get('swProductDetail').product.purchasePrices).toEqual([
                { currencyId: undefined, net: 0, linked: true, gross: 0 },
            ]);
        });

        /** @regression */
        // @deprecated tag:v6.8.0 - The test will be removed with the legacy purchase price handling.
        it.deprecated('v6.8.0.0')('should handle the purchase price if its undefined', async () => {
            wrapper = await createWrapper(
                () => Promise.resolve([]),
                () =>
                    Promise.resolve({
                        id: 'test',
                        purchasePrices: undefined,
                    }),
            );

            await wrapper.setProps({
                productId: '1234',
            });

            await wrapper.vm.loadProduct();
            await flushPromises();

            expect(Shopware.Store.get('swProductDetail').product.id).toBe('test');
            expect(Shopware.Store.get('swProductDetail').product.purchasePrices).toEqual([
                { currencyId: undefined, net: 0, linked: true, gross: 0 },
            ]);
        });
    });

    /**
     * A generated default purchase price triggered a false unsaved changes warning.
     * @regression
     * @see https://github.com/shopware/shopware/issues/18959
     */
    // @deprecated tag:v6.8.0 - The test will be removed with the legacy purchase price handling.
    it.deprecated('v6.8.0.0')('should synchronize the default purchase price with the parent product origin', async () => {
        wrapper = await createWrapper(
            () => Promise.resolve([]),
            (id) => {
                if (id === 'parent-id') {
                    return Promise.resolve({
                        id: 'parent-id',
                        purchasePrices: undefined,
                    });
                }

                return Promise.resolve({
                    id: 'test',
                    parentId: 'parent-id',
                    price: [{ currencyId: undefined, net: 84, gross: 100, linked: true }],
                    purchasePrices: [{ currencyId: undefined, net: 42, gross: 50, linked: true }],
                });
            },
        );

        await wrapper.setProps({
            productId: '1234',
        });

        await wrapper.vm.loadProduct();
        await flushPromises();

        expect(wrapper.vm.parentProduct.purchasePrices).toEqual([{ currencyId: undefined, gross: 0, net: 0, linked: true }]);
        expect(wrapper.vm.parentProduct._origin.purchasePrices).toEqual(wrapper.vm.parentProduct.purchasePrices);
    });

    /**
     * Saving a variant overwrote its inherited purchase price with 0.
     * @regression
     * @see https://github.com/shopware/shopware/issues/15358
     */
    describe('inherited purchase price of variants', () => {
        /** @regression */
        it('should not overwrite purchase price for variant products with parentId when null', async () => {
            wrapper = await createWrapper(
                () => Promise.resolve([]),
                () =>
                    Promise.resolve({
                        id: 'test',
                        parentId: 'parent-id',
                        price: null,
                        purchasePrices: null,
                    }),
            );

            await wrapper.setProps({
                productId: '1234',
            });

            await wrapper.vm.loadProduct();
            await flushPromises();

            expect(Shopware.Store.get('swProductDetail').product.id).toBe('test');
            expect(Shopware.Store.get('swProductDetail').product.purchasePrices).toBeNull();
        });

        /** @regression */
        // @deprecated tag:v6.8.0 - The test will be removed with the legacy purchase price handling.
        it.deprecated('v6.8.0.0')(
            'should not overwrite purchase price for variant products with parentId when undefined',
            async () => {
                wrapper = await createWrapper(
                    () => Promise.resolve([]),
                    () =>
                        Promise.resolve({
                            id: 'test',
                            parentId: 'parent-id',
                            price: null,
                            purchasePrices: undefined,
                        }),
                );

                await wrapper.setProps({
                    productId: '1234',
                });

                await wrapper.vm.loadProduct();
                await flushPromises();

                expect(Shopware.Store.get('swProductDetail').product.id).toBe('test');
                expect(Shopware.Store.get('swProductDetail').product.purchasePrices).toBeNull();
            },
        );
    });

    it('should keep existing purchase price for variant products with their own values', async () => {
        wrapper = await createWrapper(
            () => Promise.resolve([]),
            () =>
                Promise.resolve({
                    id: 'test',
                    parentId: 'parent-id',
                    price: [
                        {
                            currencyId: undefined,
                            net: 10,
                            gross: 12,
                            linked: true,
                        },
                    ],
                    purchasePrices: [
                        {
                            currencyId: undefined,
                            net: 5,
                            gross: 6,
                            linked: true,
                        },
                    ],
                }),
        );

        await wrapper.setProps({
            productId: '1234',
        });

        await wrapper.vm.loadProduct();
        await flushPromises();

        expect(Shopware.Store.get('swProductDetail').product.id).toBe('test');
        expect(Shopware.Store.get('swProductDetail').product.purchasePrices).toEqual([
            { currencyId: undefined, net: 5, linked: true, gross: 6 },
        ]);
    });

    // @deprecated tag:v6.8.0 - The test will be removed with the legacy purchase price handling.
    it.deprecated('v6.8.0.0')(
        'should sync purchasePrices to null when price is inherited but purchasePrices is not',
        async () => {
            wrapper = await createWrapper(
                () => Promise.resolve([]),
                () =>
                    Promise.resolve({
                        id: 'test',
                        parentId: 'parent-id',
                        price: null,
                        purchasePrices: [
                            {
                                currencyId: undefined,
                                net: 5,
                                gross: 6,
                                linked: true,
                            },
                        ],
                    }),
            );

            await wrapper.setProps({
                productId: '1234',
            });

            await wrapper.vm.loadProduct();
            await flushPromises();

            expect(Shopware.Store.get('swProductDetail').product.id).toBe('test');
            expect(Shopware.Store.get('swProductDetail').product.purchasePrices).toBeNull();
        },
    );

    /**
     * Variants with own prices kept inherited purchase prices, leaving them uneditable and unsavable.
     * @regression
     * @see https://github.com/shopware/shopware/issues/14218
     */
    // @deprecated tag:v6.8.0 - The test will be removed with the legacy purchase price handling.
    it.deprecated('v6.8.0.0')(
        'should sync purchasePrices from parent when price is not inherited but purchasePrices is',
        async () => {
            wrapper = await createWrapper(
                () => Promise.resolve([]),
                (id) => {
                    if (id === 'parent-id') {
                        return Promise.resolve({
                            id: 'parent-id',
                            price: [{ currencyId: undefined, net: 84, gross: 100, linked: true }],
                            purchasePrices: [{ currencyId: undefined, net: 42, gross: 50, linked: true }],
                        });
                    }

                    return Promise.resolve({
                        id: 'variant-id',
                        parentId: 'parent-id',
                        price: [{ currencyId: undefined, net: 84, gross: 100, linked: true }],
                        purchasePrices: null,
                    });
                },
            );

            await wrapper.setProps({
                productId: '1234',
            });

            await wrapper.vm.loadProduct();
            await flushPromises();

            expect(Shopware.Store.get('swProductDetail').product.purchasePrices).toEqual([
                { currencyId: undefined, gross: 50, net: 42, linked: true },
            ]);
        },
    );

    it('should ignore purchase price if its set', async () => {
        wrapper = await createWrapper(
            () => Promise.resolve([]),
            () =>
                Promise.resolve({
                    id: 'test',
                    purchasePrices: [
                        {
                            currencyId: undefined,
                            net: 10,
                            gross: 19,
                            linked: false,
                        },
                    ],
                }),
        );

        await wrapper.setProps({
            productId: '1234',
        });

        await wrapper.vm.loadProduct();
        await flushPromises();

        expect(Shopware.Store.get('swProductDetail').product.id).toBe('test');
        expect(Shopware.Store.get('swProductDetail').product.purchasePrices).toEqual([
            { currencyId: undefined, net: 10, linked: false, gross: 19 },
        ]);
    });

    /**
     * Cards hidden while editing a product stayed hidden when creating a new one.
     * @regression
     * @see https://github.com/shopware/shopware/pull/14663
     */
    it('should reset mode settings to default when creating a new product', async () => {
        wrapper = await createWrapper(
            () => Promise.resolve([]),
            () => Promise.resolve({}),
            null,
        );

        await flushPromises();

        expect(Shopware.Store.get('swProductDetail').modeSettings).toEqual([
            'general_information',
            'prices',
            'deliverability',
            'visibility_structure',
            'media',
            'labelling',
            'measurement',
            'selling_packaging',
            'properties',
            'essential_characteristics',
            'custom_fields',
        ]);
    });

    it('should load mode settings from cached user config when editing existing product', async () => {
        const mockSettings = {
            advancedMode: {
                label: 'sw-product.general.textAdvancedMode',
                enabled: true,
            },
            settings: [
                {
                    key: 'prices',
                    label: 'sw-product.detailBase.cardTitlePrices',
                    enabled: false,
                    name: 'general',
                },
            ],
        };

        Shopware.Service('userConfigService').search.mockImplementation((keys) => {
            if (keys.includes('mode.setting.advancedModeSettings')) {
                return Promise.resolve({
                    data: {
                        'mode.setting.advancedModeSettings': mockSettings,
                    },
                });
            }

            return Promise.resolve({ data: {} });
        });

        wrapper = await createWrapper(
            () => Promise.resolve([]),
            () => Promise.resolve({}),
            null,
        );

        await flushPromises();

        await wrapper.setProps({ productId: '1234' });
        await flushPromises();

        // 'prices' should be missing from modeSettings
        expect(Shopware.Store.get('swProductDetail').modeSettings).toEqual([
            'general_information',
            'deliverability',
            'visibility_structure',
            'media',
            'labelling',
            'measurement',
            'selling_packaging',
            'properties',
            'essential_characteristics',
            'custom_fields',
        ]);
        expect(Shopware.Service('userConfigService').search).toHaveBeenCalledWith(['mode.setting.advancedModeSettings']);
    });

    /**
     * The new product page showed the previously viewed variant's data.
     * @regression
     * @see https://github.com/shopware/shopware/pull/15396
     */
    it('should clear stale variant data when opening create page after viewing a variant product', async () => {
        await wrapper.unmount();

        const store = Shopware.Store.get('swProductDetail');
        store.product = {
            id: 'variant-123',
            parentId: 'parent-456',
            variation: [],
        };
        store.parentProduct = { id: 'parent-456', name: 'Parent Product' };

        wrapper = await createWrapper(
            () => Promise.resolve([]),
            () => Promise.resolve({ variation: [] }),
            null,
        );

        await flushPromises();
        expect(store.parentProduct).toEqual({});
    });

    describe('with the v6.8 prices card', () => {
        async function loadProduct(products) {
            wrapper = await createWrapper(
                () => Promise.resolve([]),
                (id) => Promise.resolve(products.find((product) => product.id === id)),
                products.at(-1)?.id ?? null,
            );
            await flushPromises();

            return Shopware.Store.get('swProductDetail').product;
        }

        it.activeFeatureFlags(['v6.8.0.0'])('should create a product without purchase prices', async () => {
            expect((await loadProduct([])).purchasePrices).toBeNull();
        });

        it.activeFeatureFlags(['v6.8.0.0'])('should keep the missing purchase prices of a product', async () => {
            expect((await loadProduct([{ id: 'test', purchasePrices: [] }])).purchasePrices).toBeNull();
        });

        it.activeFeatureFlags(['v6.8.0.0'])(
            'should keep the own purchase prices of a variant with inherited display prices',
            async () => {
                const purchasePrices = [{ currencyId: undefined, net: 5, gross: 6, linked: true }];

                const product = await loadProduct([
                    { id: 'parent-id', price: [{ currencyId: undefined, net: 84, gross: 100, linked: true }] },
                    { id: 'test', parentId: 'parent-id', price: null, purchasePrices },
                ]);

                expect(product.price).toBeNull();
                expect(product.purchasePrices).toEqual(purchasePrices);
            },
        );
    });
});
