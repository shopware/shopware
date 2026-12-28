/**
 * @sw-package discovery
 */

import { mount } from '@vue/test-utils';
import { markRaw } from 'vue';

async function createWrapper(options = {}) {
    const {
        measurementUnits = Promise.resolve({
            'core.measurementUnits.system': 'metric',
            'core.measurementUnits.length': 'mm',
            'core.measurementUnits.weight': 'kg',
        }),
        storeApiMcpValues = Promise.resolve({}),
        typeId = 'sales-channel-type-id',
        newSalesChannel = {},
        stubs = {},
        saveValues = jest.fn(() => Promise.resolve()),
    } = options;
    const systemConfigApiService = {
        getValues: jest.fn((domain) => (domain === 'core.mcp' ? storeApiMcpValues : measurementUnits)),
        saveValues,
    };
    const routerPush = jest.fn();
    const repositoryFactory = {
        create: () => ({
            create: () => ({ ...newSalesChannel }),
            save: () => Promise.resolve(),
            get: () =>
                Promise.resolve({
                    productExports: {
                        first: () => ({}),
                    },
                }),
            search: () => Promise.resolve([]),
        }),
    };

    const wrapper = mount(await wrapTestComponent('sw-sales-channel-create', { sync: true }), {
        global: {
            stubs: {
                'sw-page': {
                    template: `
                        <div class="sw-page">
                            <slot name="smart-bar-actions"></slot>
                        </div>
                    `,
                },
                'sw-button-process': {
                    template: '<button class="sw-button-process"></button>',
                    props: ['disabled'],
                },
                'sw-language-switch': true,
                'sw-card-view': true,
                'sw-language-info': true,
                'sw-tabs': true,
                'sw-tabs-item': true,
                'router-view': true,
                'sw-skeleton': true,
                ...stubs,
            },
            provide: {
                repositoryFactory,
                exportTemplateService: {
                    getProductExportTemplateRegistry: () => ({}),
                },
                systemConfigApiService,
            },
            mocks: {
                $route: {
                    params: {
                        id: '1a2b3c4d',
                        typeId,
                    },
                    name: '',
                },
                $router: { push: routerPush },
            },
        },
    });

    return { wrapper, systemConfigApiService, routerPush };
}

describe('src/module/sw-sales-channel/page/sw-sales-channel-create', () => {
    beforeEach(() => {
        global.activeAclRoles = [];
    });

    it('should disable the save button when privilege does not exist', async () => {
        const { wrapper } = await createWrapper();
        const saveButton = wrapper.getComponent('.sw-sales-channel-detail__save-action');

        await wrapper.setData({
            isLoading: false,
        });

        expect(saveButton.props('disabled')).toBe(true);
    });

    it('should enable the save button when privilege does exists', async () => {
        global.activeAclRoles = ['sales_channel.creator'];
        const { wrapper } = await createWrapper();

        await wrapper.setData({
            isLoading: false,
        });

        const saveButton = wrapper.getComponent('.sw-sales-channel-detail__save-action');

        expect(saveButton.props('disabled')).toBe(false);
    });

    it('should prepare measurementUnits for salesChannel with values from system config', async () => {
        const { wrapper } = await createWrapper();
        await flushPromises();

        expect(wrapper.vm.salesChannel.measurementUnits).toEqual({
            system: 'metric',
            units: {
                length: 'mm',
                weight: 'kg',
            },
        });
    });

    it('should initialize empty measurement units while system defaults are loading', async () => {
        let resolveMeasurementUnits;
        const measurementUnits = new Promise((resolve) => {
            resolveMeasurementUnits = resolve;
        });

        const { wrapper } = await createWrapper({ measurementUnits });

        expect(wrapper.vm.isLoading).toBe(true);
        expect(wrapper.vm.salesChannel.measurementUnits).toEqual({
            system: null,
            units: {
                length: null,
                weight: null,
            },
        });

        resolveMeasurementUnits({
            'core.measurementUnits.system': 'metric',
            'core.measurementUnits.length': 'mm',
            'core.measurementUnits.weight': 'kg',
        });
        await flushPromises();

        expect(wrapper.vm.isLoading).toBe(false);
        expect(wrapper.vm.salesChannel.measurementUnits).toEqual({
            system: 'metric',
            units: {
                length: 'mm',
                weight: 'kg',
            },
        });
    });

    it('should set languageId from admin context when creating sales channel', async () => {
        const mockLanguageId = '2fbb5fe2e29a4d70aa5854ce7ce3e20b';

        Shopware.Store.get('context').api.languageId = mockLanguageId;

        const { wrapper } = await createWrapper();
        await flushPromises();

        expect(wrapper.vm.salesChannel.languageId).toBe(mockLanguageId);
    });

    it('should add default language to languages collection when missing', async () => {
        const mockLanguageId = '7c3f39f2c2134f7aa42f4dcf5f3c9b1b';
        const languageCollection = {
            has: jest.fn().mockReturnValue(false),
            add: jest.fn(),
        };
        const languageRepository = {
            get: jest.fn().mockResolvedValue({ id: mockLanguageId }),
        };

        Shopware.Store.get('context').api.languageId = mockLanguageId;

        const { wrapper } = await createWrapper();
        wrapper.vm.salesChannel.languages = languageCollection;
        wrapper.vm.repositoryFactory.create = jest.fn().mockReturnValue(languageRepository);

        wrapper.vm.ensureDefaultLanguageInCollection(mockLanguageId);

        await flushPromises();

        expect(languageRepository.get).toHaveBeenCalledWith(mockLanguageId, expect.any(Object));
        expect(languageCollection.add).toHaveBeenCalledWith(expect.objectContaining({ id: mockLanguageId }));
    });

    /**
     * A new Sales Channel has no own value, so the switch shows the value for all Sales Channels, which is off by default.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/24080
     * @seeException The decisions are recorded in the issue body, which has no comment link.
     */
    it.each([
        ['off without a value for all sales channels', {}, false],
        ['on when it is switched on for all sales channels', { 'core.mcp.storeApiEnabled': true }, true],
    ])('should show the Store API MCP switch %s', async (_name, values, expected) => {
        const routedView = markRaw({
            name: 'routed-view',
            props: { storeApiMcpEnabled: { type: Boolean, default: false } },
            template: '<div class="routed-view"></div>',
        });

        const { wrapper, systemConfigApiService } = await createWrapper({
            storeApiMcpValues: Promise.resolve(values),
            typeId: Shopware.Defaults.storefrontSalesChannelTypeId,
            newSalesChannel: { id: 'new-sales-channel-id', productExports: { first: () => ({}) } },
            stubs: {
                'sw-page': { template: '<div class="sw-page"><slot name="content"></slot></div>' },
                'sw-card-view': { template: '<div class="sw-card-view"><slot /></div>' },
                'router-view': {
                    template: '<div class="router-view"><slot :Component="component" /></div>',
                    data: () => ({ component: routedView }),
                },
            },
        });
        await flushPromises();

        expect(systemConfigApiService.getValues).toHaveBeenCalledWith('core.mcp', 'new-sales-channel-id', { inherit: true });
        expect(wrapper.getComponent({ name: 'routed-view' }).props('storeApiMcpEnabled')).toBe(expected);
    });

    /**
     * The new Sales Channel is saved before the switch, so a failed switch save only shows its notification
     * and the page still moves on to the detail page instead of sending the same create again.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24093#discussion_r4942946040
     */
    it.each([
        ['saved', () => Promise.resolve(), []],
        ['not saved', () => Promise.reject(new Error('forbidden')), ['sw-sales-channel.detail.messageStoreApiMcpSaveError']],
    ])(
        'should open the detail page after saving when the switched-on value is %s',
        async (_name, saveResult, errorMessages) => {
            global.activeAclRoles = ['sales_channel.creator'];
            const saveValues = jest.fn(saveResult);
            const createNotification = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
            const routedView = markRaw({
                name: 'routed-view',
                props: { storeApiMcpEnabled: { type: Boolean, default: false } },
                emits: ['update:store-api-mcp-enabled'],
                template: '<div class="routed-view"></div>',
            });

            const { wrapper, routerPush } = await createWrapper({
                saveValues,
                typeId: Shopware.Defaults.storefrontSalesChannelTypeId,
                newSalesChannel: {
                    id: 'new-sales-channel-id',
                    name: 'New storefront',
                    customerGroupId: 'customer-group-id',
                    currencyId: 'currency-id',
                    paymentMethodId: 'payment-method-id',
                    shippingMethodId: 'shipping-method-id',
                    countryId: 'country-id',
                    navigationCategoryId: 'navigation-category-id',
                    productExports: { first: () => ({}) },
                },
                stubs: {
                    'sw-page': {
                        template:
                            '<div class="sw-page"><slot name="smart-bar-actions"></slot><slot name="content"></slot></div>',
                    },
                    'sw-card-view': { template: '<div class="sw-card-view"><slot /></div>' },
                    'router-view': {
                        template: '<div class="router-view"><slot :Component="component" /></div>',
                        data: () => ({ component: routedView }),
                    },
                    // Reports the finished save like the real button, which then lets the page move on.
                    'sw-button-process': {
                        template: '<button class="sw-button-process"></button>',
                        props: ['disabled', 'processSuccess'],
                        emits: ['update:process-success'],
                        watch: {
                            processSuccess(value) {
                                if (value) {
                                    this.$emit('update:process-success', false);
                                }
                            },
                        },
                    },
                },
            });
            await flushPromises();

            await wrapper.getComponent({ name: 'routed-view' }).vm.$emit('update:store-api-mcp-enabled', true);
            await wrapper.get('.sw-sales-channel-detail__save-action').trigger('click');
            await flushPromises();

            expect(saveValues).toHaveBeenCalledWith({ 'core.mcp.storeApiEnabled': true }, 'new-sales-channel-id');
            expect(createNotification.mock.calls.map(([notification]) => notification.message)).toEqual(errorMessages);
            expect(routerPush).toHaveBeenCalledWith({
                name: 'sw.sales.channel.detail',
                params: { id: 'new-sales-channel-id' },
            });

            createNotification.mockRestore();
        },
    );
});
