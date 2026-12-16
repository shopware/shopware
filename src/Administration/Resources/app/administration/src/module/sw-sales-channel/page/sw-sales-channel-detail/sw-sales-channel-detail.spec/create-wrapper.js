/**
 * @sw-package discovery
 */

import { mount } from '@vue/test-utils';
import SystemConfigApiService from 'src/core/service/api/system-config.api.service';

export const mockSave = jest.fn(() => Promise.resolve());
export const mockGet = jest.fn();
export const mockCreateRepository = jest.fn();
export const mockGetSystemConfig = jest.fn(() => Promise.resolve([]));
export const mockGetSystemConfigValues = jest.fn(() => Promise.resolve({}));
export const mockSaveSystemConfigValues = jest.fn(() => Promise.resolve());
export const mockGetCustomFieldSets = jest.fn(() => Promise.resolve([]));

/**
 * The real system config API service, so the deprecated `getConfig()` still runs its guard, with each schema
 * request answered by `mockGetSystemConfig`.
 */
function createSystemConfigApiService() {
    const httpClient = {
        get: async (url, { params }) => ({ data: await mockGetSystemConfig(params.domain) }),
    };

    return new SystemConfigApiService(httpClient, { getToken: () => 'token' });
}

const defaultSalesChannelResponse = {
    id: '1a2b3c4d',
    typeId: Shopware.Defaults.storefrontSalesChannelTypeId,
    name: 'Storefront',
    customerGroupId: 'customer-group-id',
    currencyId: 'currency-id',
    languageId: 'language-id',
    paymentMethodId: 'payment-method-id',
    shippingMethodId: 'shipping-method-id',
    countryId: 'country-id',
    navigationCategoryId: 'navigation-category-id',
    analyticsId: '1a2b3c',
    analytics: {
        id: '1a2b3c',
        trackingId: 'tracking-id',
    },
    productExports: {
        first: () => ({}),
    },
};

/**
 * Mounts `sw-sales-channel-detail` with the sales channel returned by `mockGet` and the repository,
 * system config and custom field services backed by the exported mocks.
 * Shared by the specs of this directory and the colocated `sw-sales-channel-detail.spec.js`.
 * @private
 * @param {Record<string, unknown> | unknown[]} [optionsOrLegacyArg]
 */
export default async function createWrapper(optionsOrLegacyArg = { id: '1a2b3c4d' }) {
    const hasOptionsShape =
        typeof optionsOrLegacyArg === 'object' &&
        optionsOrLegacyArg !== null &&
        !Array.isArray(optionsOrLegacyArg) &&
        [
            'routeParams',
            'salesChannelResponse',
            'routeName',
            'routerPush',
            'stubs',
        ].some((key) => Object.hasOwn(optionsOrLegacyArg, key));

    const normalizedOptions = Array.isArray(optionsOrLegacyArg)
        ? { routeParams: { id: '1a2b3c4d' } }
        : hasOptionsShape
          ? optionsOrLegacyArg
          : { routeParams: optionsOrLegacyArg };

    const {
        routeParams = { id: '1a2b3c4d' },
        salesChannelResponse = {},
        routeName = '',
        routerPush = jest.fn(),
        stubs = {},
    } = normalizedOptions;

    mockGet.mockResolvedValue({
        ...defaultSalesChannelResponse,
        ...salesChannelResponse,
        analytics: {
            ...defaultSalesChannelResponse.analytics,
            ...(salesChannelResponse.analytics ?? {}),
        },
        productExports: salesChannelResponse.productExports ?? defaultSalesChannelResponse.productExports,
    });

    return mount(await wrapTestComponent('sw-sales-channel-detail', { sync: true }), {
        global: {
            stubs: {
                'sw-page': {
                    template: `
    <div class="sw-page">
        <slot name="smart-bar-actions"></slot>
        <slot name="content"></slot>
    </div>
                    `,
                },
                'sw-button-process': {
                    template: '<button class="sw-button-process"></button>',
                    props: ['disabled'],
                },
                'sw-language-switch': true,
                'sw-card-view': {
                    template: '<div class="sw-card-view"><slot /></div>',
                },
                'sw-language-info': true,
                'sw-tabs': {
                    name: 'sw-tabs',
                    template: '<div class="sw-tabs"><slot /></div>',
                    props: ['positionIdentifier'],
                },
                'sw-tabs-item': {
                    name: 'sw-tabs-item',
                    template: '<div class="sw-tabs-item"><slot /></div>',
                    props: ['route', 'title', 'disabled'],
                },
                'mt-tabs': {
                    name: 'mt-tabs',
                    template: '<div class="mt-tabs"></div>',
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
                },
                'router-view': true,
                'sw-skeleton': true,
                'mt-banner': {
                    template: '<div class="mt-banner"><slot /></div>',
                    props: ['variant', 'title'],
                },
                'mt-button': {
                    template: '<button class="mt-button"><slot /></button>',
                    props: ['variant', 'size'],
                },
                ...stubs,
            },
            provide: {
                repositoryFactory: {
                    create: (...args) => {
                        mockCreateRepository(...args);

                        return {
                            create: () => ({}),
                            get: mockGet,
                            search: () => Promise.resolve([]),
                            delete: () => Promise.resolve(),
                            save: mockSave,
                        };
                    },
                },
                exportTemplateService: {
                    getProductExportTemplateRegistry: () => ({}),
                },
                systemConfigApiService: Object.assign(createSystemConfigApiService(), {
                    getValues: mockGetSystemConfigValues,
                    saveValues: mockSaveSystemConfigValues,
                    batchSave: () => Promise.resolve(),
                }),
                customFieldDataProviderService: {
                    getCustomFieldSets: mockGetCustomFieldSets,
                },
            },
            mocks: {
                $route: {
                    params: routeParams,
                    name: routeName,
                },
                $router: {
                    push: routerPush,
                },
            },
        },
    });
}
