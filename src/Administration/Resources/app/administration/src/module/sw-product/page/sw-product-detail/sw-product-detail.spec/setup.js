/**
 * @sw-package inventory
 */

import { mount } from '@vue/test-utils';
import 'src/module/sw-settings-seo/component/sw-seo-url/store';

/**
 * An advanced mode user setting with the switch on and the general tab cards enabled.
 * Assign it to the `advancedModeSetting` store state to show the advanced tabs.
 */
export const advancedModeSettings = {
    value: {
        advancedMode: {
            label: 'sw-product.general.textAdvancedMode',
            enabled: true,
        },
        settings: [
            {
                key: 'general_information',
                label: 'sw-product.detailBase.cardTitleProductInfo',
                enabled: true,
                name: 'general',
            },
            {
                key: 'prices',
                label: 'sw-product.detailBase.cardTitlePrices',
                enabled: true,
                name: 'general',
            },
            {
                key: 'deliverability',
                label: 'sw-product.detailBase.cardTitleDeliverabilityInfo',
                enabled: true,
                name: 'general',
            },
            {
                key: 'visibility_structure',
                label: 'sw-product.detailBase.cardTitleVisibilityStructure',
                enabled: true,
                name: 'general',
            },
            {
                key: 'labelling',
                label: 'sw-product.detailBase.cardTitleSettings',
                enabled: true,
                name: 'general',
            },
        ],
    },
};

const defaultSalesChannelData = {
    'core.defaultSalesChannel.active': false,
    'core.defaultSalesChannel.salesChannel': ['98432def39fc4624b33213a56b8c944d'],
    'core.defaultSalesChannel.visibility': {
        '98432def39fc4624b33213a56b8c944d': 10,
    },
};

export const updateCanonicalUrlMock = jest.fn(() => Promise.resolve());

/**
 * Mounts `sw-product-detail` with its services and child components stubbed.
 * Use it for a test that needs another product, route or repository than `setupProductDetailPage()` mounts.
 */
export async function createWrapper(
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

/**
 * Keeps the page's own baselined deprecations out of `console.error` and returns the function that restores it.
 * Call it in `beforeAll` of every spec that mounts the page, and the returned function in `afterAll`.
 */
export function silenceBaselinedPageDeprecations() {
    const consoleError = console.error;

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

    return () => {
        console.error = consoleError;
    };
}

/**
 * Replaces the `cmsPage` store with a stub, so the page can reset it without loading CMS data.
 * Call it once in `beforeAll` of every spec that mounts the page.
 */
export function registerCmsPageStoreStub() {
    Shopware.Store.unregister('cmsPage');
    Shopware.Store.register({
        id: 'cmsPage',
        actions: {
            resetCmsPageState: () => {},
        },
    });
}

/**
 * Resets the mocks and mounts the page for an existing product with an empty user config.
 * Call it in `beforeEach` and unmount the returned wrapper in `afterEach`.
 */
export async function setupProductDetailPage() {
    jest.restoreAllMocks();
    jest.spyOn(Shopware.Service('userConfigService'), 'search').mockResolvedValue({ data: {} });
    jest.spyOn(Shopware.Service('userConfigService'), 'upsert').mockResolvedValue();

    const wrapper = await createWrapper();

    Shopware.Store.get('swProductDetail').setLengthUnit = jest.fn();
    Shopware.Store.get('swProductDetail').setWeightUnit = jest.fn();

    return wrapper;
}
