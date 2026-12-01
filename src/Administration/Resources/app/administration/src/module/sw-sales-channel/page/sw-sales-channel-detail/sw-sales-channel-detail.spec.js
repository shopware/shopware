/* eslint-disable sw-test-rules/test-file-max-lines-warning */

/**
 * @sw-package discovery
 */

import { mount } from '@vue/test-utils';
import SystemConfigApiService from 'src/core/service/api/system-config.api.service';
import { deprecations } from 'test/_helper_/deprecations';

const mockSave = jest.fn(() => Promise.resolve());
const mockGet = jest.fn();
const mockCreateRepository = jest.fn();
const mockGetSystemConfig = jest.fn(() => Promise.resolve([]));
const mockGetSystemConfigValues = jest.fn(() => Promise.resolve({}));
const mockGetCustomFieldSets = jest.fn(() => Promise.resolve([]));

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

async function createWrapper(optionsOrLegacyArg = { id: '1a2b3c4d' }) {
    const hasOptionsShape =
        typeof optionsOrLegacyArg === 'object' &&
        optionsOrLegacyArg !== null &&
        !Array.isArray(optionsOrLegacyArg) &&
        [
            'routeParams',
            'salesChannelResponse',
            'routeName',
            'routerPush',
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

/**
 * Tab labels of whichever tab implementation rendered. The tests below used to read them off
 * `wrapper.text()`, which only worked while a local feature mock kept the component on the legacy
 * `sw-tabs` branch — the `mt-tabs` stub renders no labels at all.
 */
function tabLabels(wrapper) {
    const meteorTabs = wrapper.findComponent({ name: 'mt-tabs' });

    if (meteorTabs.exists()) {
        return meteorTabs.props('items').map((item) => item.label);
    }

    return wrapper.findAll('.sw-tabs-item').map((tab) => tab.text());
}

describe('src/module/sw-sales-channel/page/sw-sales-channel-detail', () => {
    beforeEach(() => {
        global.activeAclRoles = [];
        mockSave.mockClear();
        mockGet.mockClear();
        mockCreateRepository.mockClear();
        mockGetSystemConfig.mockClear();
        mockGetSystemConfigValues.mockClear();
        mockGetCustomFieldSets.mockClear();
        Shopware.Store.get('error').resetApiErrors();
    });

    it('loads custom field sets through the shared provider', async () => {
        await createWrapper();

        expect(mockGetCustomFieldSets).toHaveBeenCalledWith('sales_channel', false, 100);
    });

    it('should disable the save button when privilege does not exist', async () => {
        const wrapper = await createWrapper();
        const saveButton = wrapper.getComponent('.sw-sales-channel-detail__save-action');

        await wrapper.setData({
            isLoading: false,
        });

        expect(saveButton.props('disabled')).toBe(true);
    });

    it('should enable the save button when privilege does exists', async () => {
        global.activeAclRoles = ['sales_channel.editor'];
        const wrapper = await createWrapper();

        await wrapper.setData({
            isLoading: false,
        });

        const saveButton = wrapper.getComponent('.sw-sales-channel-detail__save-action');

        expect(saveButton.props('disabled')).toBe(false);
    });

    it('should remove analytics association on save when analyticsId is empty', async () => {
        const wrapper = await createWrapper(['sales_channel.editor']);

        await wrapper.setData({
            isLoading: false,
        });

        wrapper.vm.salesChannel.analytics.trackingId = null;

        const analyticsId = wrapper.vm.updateAnalytics();

        expect(typeof analyticsId).toBe('string');
        expect(wrapper.vm.salesChannel.analyticsId).toBeNull();
        expect(wrapper.vm.salesChannel.analytics).toBeUndefined();
    });

    it('should not remove analytics association on save when analyticsId is not empty', async () => {
        global.activeAclRoles = ['sales_channel.editor'];
        const wrapper = await createWrapper();

        await wrapper.setData({
            isLoading: false,
        });

        const analyticsId = wrapper.vm.updateAnalytics();

        expect(typeof analyticsId).toBe('string');
        expect(wrapper.vm.salesChannel.analyticsId).toBe('1a2b3c');
        expect(wrapper.vm.salesChannel.analytics.id).toEqual(wrapper.vm.salesChannel.analyticsId);
    });

    it.each([
        ['paymentMethods', 'distinguishableName'],
        ['shippingMethods', 'name'],
        ['countries', 'name'],
        ['currencies', 'name'],
        ['languages', 'name'],
    ])('should load %s association with alphabetical sort', async (associationName, sortField) => {
        await createWrapper();

        const criteria = mockGet.mock.calls[0][2];
        expect(criteria.parse().associations[associationName].sort[0]).toEqual({
            field: sortField,
            order: 'ASC',
            naturalSorting: false,
        });
    });

    it('should load languages association with active language filter', async () => {
        await createWrapper();

        const criteria = mockGet.mock.calls[0][2];
        expect(criteria.parse().associations.languages.filter).toEqual([{ type: 'equals', field: 'active', value: true }]);
    });

    it('should allow storefront and headless sales channels as product export source', async () => {
        const wrapper = await createWrapper();

        const filters = wrapper.vm.storefrontSalesChannelCriteria.filters;

        expect(filters).toEqual([
            {
                type: 'equalsAny',
                field: 'typeId',
                value: [Shopware.Defaults.storefrontSalesChannelTypeId, Shopware.Defaults.apiSalesChannelTypeId].join('|'),
            },
        ]);
    });

    it('should provide agentic commerce export config accessor for child views', async () => {
        const wrapper = await createWrapper();

        await wrapper.setData({
            agenticCommerceExportConfig: [
                {
                    provider: 'open-ai',
                    elements: [],
                    values: {},
                    isLoading: false,
                },
            ],
        });

        const provide = wrapper.vm.$options.provide.call(wrapper.vm);

        expect(typeof provide.swSalesChannelDetailGetAgenticCommerceExportConfig).toBe('function');
        expect(provide.swSalesChannelDetailGetAgenticCommerceExportConfig()).toEqual(wrapper.vm.agenticCommerceExportConfig);
    });

    // @deprecated tag:v6.8.0 - Test will be removed together with the Agentic Commerce members.
    it.deprecated('v6.8.0.0')(
        'should load agentic commerce export config in create flow when route has typeId but no id',
        async () => {
            mockGetSystemConfig.mockResolvedValueOnce([
                {
                    elements: [
                        {
                            name: 'core.openAiProductExport.returnPolicyUrl',
                        },
                    ],
                },
            ]);

            const wrapper = await createWrapper({
                typeId: Shopware.Defaults.agenticCommerceTypeId,
            });

            wrapper.vm.salesChannel = {
                id: 'new-sales-channel-id',
                typeId: Shopware.Defaults.agenticCommerceTypeId,
            };

            await wrapper.vm.loadEntityData();
            await flushPromises();

            expect(mockGetSystemConfig).toHaveBeenCalledWith('core.openAiProductExport');
            expect(mockGetSystemConfigValues).toHaveBeenCalledWith('core.openAiProductExport', 'new-sales-channel-id');
            expect(wrapper.vm.agenticCommerceExportConfig[0].elements).toHaveLength(1);
        },
    );

    // @deprecated tag:v6.8.0 - Test will be removed together with the Agentic Commerce members.
    it.deprecated('v6.8.0.0')(
        'shows the insights tab for agentic commerce channels and hides storefront analytics',
        async () => {
            const wrapper = await createWrapper({
                routeParams: {
                    id: '1a2b3c4d',
                },
                salesChannelResponse: {
                    typeId: Shopware.Defaults.agenticCommerceTypeId,
                },
            });

            await flushPromises();

            expect(tabLabels(wrapper).join(' ')).toContain('sw-sales-channel.detail.productExport.tabInsights');
            expect(tabLabels(wrapper).join(' ')).not.toContain('sw-sales-channel.detail.tabAnalytics');
        },
    );

    it('shows storefront analytics tab for storefront channels and hides insights', async () => {
        const wrapper = await createWrapper({
            routeParams: {
                id: '1a2b3c4d',
            },
            salesChannelResponse: {
                typeId: Shopware.Defaults.storefrontSalesChannelTypeId,
            },
        });

        await flushPromises();

        const labels = tabLabels(wrapper);

        expect(labels.join(' ')).toContain('sw-sales-channel.detail.tabAnalytics');
        expect(labels.join(' ')).toContain('sw-sales-channel.detail.tabAgenticFiles');
        expect(labels.join(' ')).not.toContain('sw-sales-channel.detail.productExport.tabInsights');
        expect(labels[labels.length - 1]).toContain('sw-sales-channel.detail.tabAgenticFiles');
    });

    it('shows agentic files tab for headless sales channels', async () => {
        const wrapper = await createWrapper({
            routeParams: {
                id: '1a2b3c4d',
            },
            salesChannelResponse: {
                typeId: Shopware.Defaults.apiSalesChannelTypeId,
            },
        });

        await flushPromises();

        expect(tabLabels(wrapper).join(' ')).toContain('sw-sales-channel.detail.tabAgenticFiles');
    });

    it('hides the insights tab for product comparison channels', async () => {
        const wrapper = await createWrapper({
            salesChannelResponse: {
                typeId: Shopware.Defaults.productComparisonTypeId,
            },
        });

        await flushPromises();

        expect(tabLabels(wrapper).join(' ')).not.toContain('sw-sales-channel.detail.productExport.tabInsights');
        expect(tabLabels(wrapper).join(' ')).not.toContain('sw-sales-channel.detail.tabAgenticFiles');
    });

    it('returns true for isProductExportChannel on product comparison channels', async () => {
        const wrapper = await createWrapper({
            salesChannelResponse: {
                typeId: Shopware.Defaults.productComparisonTypeId,
            },
        });

        await flushPromises();

        expect(wrapper.vm.isProductExportChannel).toBe(true);
    });

    // @deprecated tag:v6.8.0 - Test will be removed together with the Agentic Commerce members.
    it.deprecated('v6.8.0.0')('returns true for isProductExportChannel on agentic commerce channels', async () => {
        const wrapper = await createWrapper({
            salesChannelResponse: {
                typeId: Shopware.Defaults.agenticCommerceTypeId,
            },
        });

        await flushPromises();

        expect(wrapper.vm.isProductExportChannel).toBe(true);
    });

    it('returns false for isProductExportChannel on storefront channels', async () => {
        const wrapper = await createWrapper({
            salesChannelResponse: {
                typeId: Shopware.Defaults.storefrontSalesChannelTypeId,
            },
        });

        await flushPromises();

        expect(wrapper.vm.isProductExportChannel).toBe(false);
    });

    /**
     * Changing the default language while removing the old one failed in one save.
     * @regression
     * @see https://github.com/shopware/shopware/issues/6247
     */
    it('should create the sales channel repository with sync enabled', async () => {
        await createWrapper();
        await flushPromises();

        expect(mockCreateRepository).toHaveBeenCalledWith('sales_channel', null, { useSync: true });
    });

    /**
     * Saving on language switch reloaded the entity twice and showed data of the wrong language.
     * @regression
     * @see https://github.com/shopware/shopware/issues/14283
     */
    it('should save without reloading entity data when saveOnLanguageChange is called', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        mockGet.mockClear();

        await expect(wrapper.vm.saveOnLanguageChange()).resolves.toBe(true);
        await flushPromises();

        expect(mockSave).toHaveBeenCalledTimes(1);
        expect(mockGet).not.toHaveBeenCalled();
    });

    it('should save and reload entity data when onSave is called', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        mockGet.mockClear();

        await wrapper.vm.onSave();
        await flushPromises();

        expect(mockSave).toHaveBeenCalledTimes(1);
        expect(mockGet).toHaveBeenCalledTimes(1);
    });

    it('should reject saveOnLanguageChange without reloading entity data when saving fails', async () => {
        mockSave.mockRejectedValueOnce(new Error('Save failed'));

        const wrapper = await createWrapper();
        await flushPromises();

        mockGet.mockClear();

        await expect(wrapper.vm.saveOnLanguageChange()).rejects.toBeUndefined();
        await flushPromises();

        expect(wrapper.vm.isSaveSuccessful).toBe(false);
        expect(wrapper.vm.isLoading).toBe(false);
        expect(mockGet).not.toHaveBeenCalled();
    });

    /**
     * Saving with missing required fields blocked inputs until reload instead of showing field errors.
     * @regression
     * @see https://github.com/shopware/shopware/issues/12964
     */
    it('should reject saveOnLanguageChange without saving when a required sales channel field is missing', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        mockSave.mockClear();
        wrapper.vm.createNotificationError = jest.fn();
        wrapper.vm.salesChannel.languageId = null;

        await expect(wrapper.vm.saveOnLanguageChange()).rejects.toBeUndefined();
        await flushPromises();

        expect(mockSave).not.toHaveBeenCalled();
        expect(wrapper.vm.createNotificationError).toHaveBeenCalledWith({
            message: 'global.notification.notificationSaveErrorMessageRequiredFieldsInvalid',
        });
        expect(Shopware.Store.get('error').api.sales_channel['1a2b3c4d'].languageId).toBeDefined();
        expect(wrapper.vm.isLoading).toBe(false);
    });

    it('should handle errors in onSave without reloading entity data', async () => {
        mockSave.mockRejectedValueOnce(new Error('Save failed'));

        const wrapper = await createWrapper();
        await flushPromises();

        mockGet.mockClear();

        await wrapper.vm.onSave();
        await flushPromises();

        expect(wrapper.vm.isSaveSuccessful).toBe(false);
        expect(wrapper.vm.isLoading).toBe(false);
        expect(mockGet).not.toHaveBeenCalled();
    });

    /**
     * Saving with missing required fields blocked inputs until reload instead of showing field errors.
     * @regression
     * @see https://github.com/shopware/shopware/issues/12964
     */
    it('should show validation errors without saving when a required sales channel field is missing', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        mockSave.mockClear();
        wrapper.vm.createNotificationError = jest.fn();
        wrapper.vm.salesChannel.languageId = null;

        await wrapper.vm.onSave();
        await flushPromises();

        expect(mockSave).not.toHaveBeenCalled();
        expect(wrapper.vm.createNotificationError).toHaveBeenCalledWith({
            message: 'global.notification.notificationSaveErrorMessageRequiredFieldsInvalid',
        });
        expect(Shopware.Store.get('error').api.sales_channel['1a2b3c4d'].languageId).toBeDefined();
        expect(wrapper.vm.isLoading).toBe(false);
    });

    it('should keep backend validation errors when product comparison local validation fails', async () => {
        const wrapper = await createWrapper({
            salesChannelResponse: {
                typeId: Shopware.Defaults.productComparisonTypeId,
            },
        });
        await flushPromises();

        const errorStore = Shopware.Store.get('error');
        const resetApiErrorsSpy = jest.spyOn(errorStore, 'resetApiErrors');

        errorStore.addApiError({
            expression: 'product_export.product-export-id.fileName',
            error: new Shopware.Classes.ShopwareError({
                code: 'PRODUCT_EXPORT_FILE_NAME_REQUIRED',
                detail: 'File name is required',
            }),
        });

        wrapper.vm.salesChannel.name = '';

        wrapper.vm.validateRequiredSalesChannelFields();

        expect(resetApiErrorsSpy).not.toHaveBeenCalled();
        expect(errorStore.api.product_export['product-export-id'].fileName).toBeDefined();
        expect(errorStore.api.sales_channel['1a2b3c4d'].name).toBeDefined();
    });

    it('should clear required field errors when missing values are filled', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        wrapper.vm.salesChannel.languageId = null;
        wrapper.vm.validateRequiredSalesChannelFields();

        expect(Shopware.Store.get('error').api.sales_channel['1a2b3c4d'].languageId).toBeDefined();

        wrapper.vm.salesChannel.languageId = 'language-id';
        await flushPromises();

        expect(Shopware.Store.get('error').api.sales_channel['1a2b3c4d'].languageId).toBeUndefined();
    });

    /**
     * The product comparison template select stayed blank after the template was saved.
     * @regression
     * @see https://github.com/shopware/shopware/issues/9132
     */
    it('should detect current template on load when product export bodyTemplate matches', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const template = { name: 'open_ai', bodyTemplate: '{{ feedRow|json_encode }}' };
        wrapper.vm.productComparison.templates = { open_ai: template };
        wrapper.vm.productComparison.templateOptions = [template];
        wrapper.vm.salesChannel.productExports = {
            first: () => ({ bodyTemplate: template.bodyTemplate }),
        };

        wrapper.vm.detectCurrentTemplate();

        expect(wrapper.vm.productComparison.templateName).toBe('open_ai');
    });

    it('should not detect a template when bodyTemplate does not match any registered template', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const template = { name: 'open_ai', bodyTemplate: '{{ feedRow|json_encode }}' };
        wrapper.vm.productComparison.templates = { open_ai: template };
        wrapper.vm.productComparison.templateOptions = [template];
        wrapper.vm.salesChannel.productExports = {
            first: () => ({ bodyTemplate: '<custom>{{ product.name }}</custom>' }),
        };

        wrapper.vm.detectCurrentTemplate();

        expect(wrapper.vm.productComparison.templateName).toBeNull();
    });

    it('should set templateName without modal when selecting a template with unchanged content', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const template = { bodyTemplate: '<item />', headerTemplate: '<?xml ?>' };
        wrapper.vm.productComparison.templates = { google: template };
        wrapper.vm.salesChannel.productExports = {
            first: () => ({ bodyTemplate: '<item />', headerTemplate: '<?xml ?>' }),
        };

        wrapper.vm.onTemplateSelected('google');

        expect(wrapper.vm.productComparison.templateName).toBe('google');
        expect(wrapper.vm.productComparison.showTemplateModal).toBe(false);
    });

    it('should store previousTemplateName and show modal when template content differs', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        wrapper.vm.productComparison.templateName = 'google';
        wrapper.vm.productComparison.templates = {
            idealo: { name: 'idealo', bodyTemplate: '"sku"|"title"' },
        };
        wrapper.vm.salesChannel.productExports = {
            first: () => ({ bodyTemplate: '<item />' }),
        };

        wrapper.vm.onTemplateSelected('idealo');

        expect(wrapper.vm.productComparison.previousTemplateName).toBe('google');
        expect(wrapper.vm.productComparison.templateName).toBe('idealo');
        expect(wrapper.vm.productComparison.showTemplateModal).toBe(true);
    });

    it('should restore previousTemplateName when template modal is closed', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        wrapper.vm.productComparison.templateName = 'idealo';
        wrapper.vm.productComparison.previousTemplateName = 'google';
        wrapper.vm.productComparison.showTemplateModal = true;
        wrapper.vm.productComparison.selectedTemplate = { bodyTemplate: '"sku"' };

        wrapper.vm.onTemplateModalClose();

        expect(wrapper.vm.productComparison.templateName).toBe('google');
        expect(wrapper.vm.productComparison.previousTemplateName).toBeNull();
        expect(wrapper.vm.productComparison.selectedTemplate).toBeNull();
        expect(wrapper.vm.productComparison.showTemplateModal).toBe(false);
    });

    it('should apply template with providerName mapping on modal confirm', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        wrapper.vm.productComparison.previousTemplateName = 'google';
        wrapper.vm.productComparison.templateName = 'open_ai';
        wrapper.vm.productComparison.selectedTemplate = {
            bodyTemplate: '{{ feedRow }}',
            headerTemplate: '',
            footerTemplate: '',
            providerName: 'open-ai',
        };
        wrapper.vm.productComparison.showTemplateModal = true;

        const productExport = wrapper.vm.productExport;

        wrapper.vm.onTemplateModalConfirm();

        expect(productExport.bodyTemplate).toBe('{{ feedRow }}');
        expect(productExport.provider).toBe('open-ai');
        expect(wrapper.vm.productComparison.templateName).toBe('open_ai');
        expect(wrapper.vm.productComparison.previousTemplateName).toBeNull();
        expect(wrapper.vm.productComparison.showTemplateModal).toBe(false);
    });

    // @deprecated tag:v6.8.0 - Test will be removed together with the Agentic Commerce members.
    it.deprecated('v6.8.0.0')('should return true when required agentic commerce fields have values', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        await wrapper.setData({
            agenticCommerceExportConfig: [
                {
                    provider: 'open-ai',
                    elements: [
                        {
                            name: 'core.openAiProductExport.returnPolicyUrl',
                            config: { required: true },
                        },
                    ],
                    values: { 'core.openAiProductExport.returnPolicyUrl': 'https://example.com/returns' },
                    errors: {},
                    isLoaded: true,
                    isLoading: false,
                },
            ],
        });

        expect(wrapper.vm.validateAgenticCommerceExportConfig()).toBe(true);
        expect(deprecations).toHaveTriggered(
            'sw-sales-channel-detail.validateAgenticCommerceExportConfig() is deprecated. Will be removed.',
        );
        expect(wrapper.vm.agenticCommerceExportConfig[0].errors).toEqual({});
    });

    // @deprecated tag:v6.8.0 - Test will be removed together with the Agentic Commerce members.
    it.deprecated('v6.8.0.0')(
        'should return false and sets field error when a required agentic commerce field is empty',
        async () => {
            const wrapper = await createWrapper();
            await flushPromises();

            await wrapper.setData({
                agenticCommerceExportConfig: [
                    {
                        provider: 'open-ai',
                        elements: [
                            {
                                name: 'core.openAiProductExport.returnPolicyUrl',
                                config: { required: true },
                            },
                        ],
                        values: {},
                        errors: {},
                        isLoaded: true,
                        isLoading: false,
                    },
                ],
            });

            const result = wrapper.vm.validateAgenticCommerceExportConfig();
            expect(deprecations).toHaveTriggered(
                'sw-sales-channel-detail.validateAgenticCommerceExportConfig() is deprecated. Will be removed.',
            );

            expect(result).toBe(false);
            expect(
                wrapper.vm.agenticCommerceExportConfig[0].errors['core.openAiProductExport.returnPolicyUrl'],
            ).toBeDefined();
            expect(wrapper.vm.agenticCommerceExportConfig[0].errors['core.openAiProductExport.returnPolicyUrl'].code).toBe(
                'c1051bb4-d103-4f74-8988-acbcafc7fdc3',
            );
        },
    );

    // @deprecated tag:v6.8.0 - Test will be removed together with the Agentic Commerce members.
    it.deprecated('v6.8.0.0')('should not call save when a required agentic commerce field is empty', async () => {
        const wrapper = await createWrapper({
            salesChannelResponse: {
                typeId: Shopware.Defaults.agenticCommerceTypeId,
            },
        });

        await flushPromises();
        mockSave.mockClear();

        await wrapper.setData({
            isLoading: true,
            agenticCommerceExportConfig: [
                {
                    provider: 'open-ai',
                    elements: [
                        {
                            name: 'core.openAiProductExport.returnPolicyUrl',
                            config: { required: true },
                        },
                    ],
                    values: {},
                    errors: {},
                    isLoaded: true,
                    isLoading: false,
                },
            ],
        });

        await wrapper.vm.onSave();
        await flushPromises();

        expect(mockSave).not.toHaveBeenCalled();
        expect(wrapper.vm.isLoading).toBe(false);
    });

    describe('deprecation banner for agentic commerce channels', () => {
        let originalBundles;

        beforeEach(() => {
            originalBundles = Shopware.Context.app.config.bundles;
        });

        afterEach(() => {
            Shopware.Context.app.config.bundles = originalBundles;
        });

        // @deprecated tag:v6.8.0 - Test will be removed together with the Agentic Commerce members.
        it.deprecated('v6.8.0.0')(
            'shows the banner for agentic commerce channels when SwagAgenticCommerce is not installed',
            async () => {
                Shopware.Context.app.config.bundles = {};

                const wrapper = await createWrapper({
                    salesChannelResponse: {
                        typeId: Shopware.Defaults.agenticCommerceTypeId,
                    },
                });

                await flushPromises();

                expect(wrapper.vm.deprecatedShowAgenticCommerceDeprecationBanner).toBe(true);
                expect(wrapper.find('.mt-banner').exists()).toBe(true);
            },
        );

        it('hides the banner when SwagAgenticCommerce plugin is installed', async () => {
            Shopware.Context.app.config.bundles = { SwagAgenticCommerce: { css: [], js: [] } };

            const wrapper = await createWrapper({
                salesChannelResponse: {
                    typeId: Shopware.Defaults.agenticCommerceTypeId,
                },
            });

            await flushPromises();

            expect(wrapper.find('.mt-banner').exists()).toBe(false);
        });

        it('hides the banner for non-agentic sales channel types', async () => {
            Shopware.Context.app.config.bundles = {};

            const wrapper = await createWrapper({
                salesChannelResponse: {
                    typeId: Shopware.Defaults.storefrontSalesChannelTypeId,
                },
            });

            await flushPromises();

            expect(wrapper.find('.mt-banner').exists()).toBe(false);
        });

        // @deprecated tag:v6.8.0 - Test will be removed together with the Agentic Commerce members.
        it.deprecated('v6.8.0.0')(
            'navigates to the extension store landing page when the detail route does not exist',
            async () => {
                Shopware.Context.app.config.bundles = {};

                const wrapper = await createWrapper({
                    salesChannelResponse: {
                        typeId: Shopware.Defaults.agenticCommerceTypeId,
                    },
                });

                const mockPush = jest.fn().mockResolvedValue(undefined);
                wrapper.vm.$router = {
                    hasRoute: jest.fn().mockReturnValue(false),
                    push: mockPush,
                };

                await flushPromises();

                wrapper.vm.deprecatedOnClickInstallAgenticCommercePlugin();
                await flushPromises();

                expect(mockPush).toHaveBeenCalledWith({ name: 'sw.extension.store.landing-page' });
            },
        );

        // @deprecated tag:v6.8.0 - Test will be removed together with the Agentic Commerce members.
        it.deprecated('v6.8.0.0')('navigates to the extension store when the route exists', async () => {
            Shopware.Context.app.config.bundles = {};

            const wrapper = await createWrapper({
                salesChannelResponse: {
                    typeId: Shopware.Defaults.agenticCommerceTypeId,
                },
            });

            const mockPush = jest.fn().mockResolvedValue(undefined);
            wrapper.vm.$router = {
                hasRoute: jest.fn().mockReturnValue(true),
                push: mockPush,
            };

            await flushPromises();

            wrapper.vm.deprecatedOnClickInstallAgenticCommercePlugin();
            await flushPromises();

            expect(mockPush).toHaveBeenCalledWith({
                name: 'sw.extension.store.detail',
                params: { id: '21761' },
            });
        });
    });

    // @deprecated tag:v6.8.0 - Test will be removed together with the Agentic Commerce members.
    it.deprecated('v6.8.0.0')(
        'should ignore required fields of inactive providers when validating agentic commerce config',
        async () => {
            const wrapper = await createWrapper({
                salesChannelResponse: {
                    typeId: Shopware.Defaults.agenticCommerceTypeId,
                    productExports: {
                        first: () => ({ provider: 'google' }),
                    },
                },
            });
            await flushPromises();

            await wrapper.setData({
                agenticCommerceExportConfig: [
                    {
                        provider: 'open-ai',
                        elements: [
                            {
                                name: 'core.openAiProductExport.returnPolicyUrl',
                                config: { required: true },
                            },
                        ],
                        values: {},
                        errors: {},
                        isLoaded: true,
                        isLoading: false,
                    },
                    {
                        provider: 'google',
                        elements: [],
                        values: {},
                        errors: {},
                        isLoaded: true,
                        isLoading: false,
                    },
                ],
            });

            expect(wrapper.vm.productExport.provider).toBe('google');
            expect(wrapper.vm.validateAgenticCommerceExportConfig()).toBe(true);
            expect(deprecations).toHaveTriggered(
                'sw-sales-channel-detail.validateAgenticCommerceExportConfig() is deprecated. Will be removed.',
            );
            expect(wrapper.vm.agenticCommerceExportConfig[0].errors).toEqual({});
        },
    );
});
