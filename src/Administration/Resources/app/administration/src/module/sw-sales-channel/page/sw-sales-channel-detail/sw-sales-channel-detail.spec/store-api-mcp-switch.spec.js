/**
 * @sw-package discovery
 */

import { markRaw } from 'vue';
import createWrapper, { mockGetSystemConfigValues, mockSave, mockSaveSystemConfigValues } from './create-wrapper';

const CONFIG_KEY = 'core.mcp.storeApiEnabled';
const SALES_CHANNEL_ID = '1a2b3c4d';

/**
 * Stands in for the routed view, so the tests see the value the page passes down and can change it like the switch does.
 */
const routedView = markRaw({
    name: 'routed-view',
    props: {
        storeApiMcpEnabled: {
            type: Boolean,
            default: false,
        },
    },
    emits: ['update:store-api-mcp-enabled'],
    template: '<div class="routed-view"></div>',
});

const routerViewStub = {
    template: '<div class="router-view"><slot :Component="component" /></div>',
    data: () => ({ component: routedView }),
};

function mockStoreApiMcpValue(value) {
    mockGetSystemConfigValues.mockImplementation((domain) => {
        return Promise.resolve(domain === 'core.mcp' && value !== undefined ? { [CONFIG_KEY]: value } : {});
    });
}

async function createSwitchWrapper(salesChannelResponse = {}) {
    const wrapper = await createWrapper({
        routeParams: { id: SALES_CHANNEL_ID },
        salesChannelResponse,
        stubs: { 'router-view': routerViewStub },
    });
    await flushPromises();

    return wrapper;
}

async function save(wrapper) {
    await wrapper.get('.sw-sales-channel-detail__save-action').trigger('click');
    await flushPromises();
}

/**
 * The Store API MCP endpoint is switched on or off per Sales Channel and saved together with the Sales Channel.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/24080
 * @seeException The decisions are recorded in the issue body, which has no comment link.
 */
describe('src/module/sw-sales-channel/page/sw-sales-channel-detail store API MCP switch', () => {
    beforeEach(() => {
        global.activeAclRoles = ['sales_channel.editor'];
        mockGetSystemConfigValues.mockReset();
        mockSave.mockClear();
        mockSaveSystemConfigValues.mockReset();
        mockSaveSystemConfigValues.mockResolvedValue();
        mockStoreApiMcpValue(undefined);
    });

    /** @behavior */
    it('should pass the value that applies to the sales channel, including the value for all sales channels', async () => {
        mockStoreApiMcpValue(true);

        const wrapper = await createSwitchWrapper();

        expect(mockGetSystemConfigValues).toHaveBeenCalledWith('core.mcp', SALES_CHANNEL_ID, { inherit: true });
        expect(wrapper.getComponent({ name: 'routed-view' }).props('storeApiMcpEnabled')).toBe(true);
    });

    /** @behavior */
    it('should pass off when no value is stored', async () => {
        const wrapper = await createSwitchWrapper();

        expect(wrapper.getComponent({ name: 'routed-view' }).props('storeApiMcpEnabled')).toBe(false);
    });

    /** @behavior */
    it('should not load the value for a sales channel type without Store API access', async () => {
        await createSwitchWrapper({ typeId: Shopware.Defaults.productComparisonTypeId });

        expect(mockGetSystemConfigValues).not.toHaveBeenCalledWith('core.mcp', expect.anything(), expect.anything());
    });

    /** @behavior */
    it('should not save an unchanged value, so the sales channel keeps the value for all sales channels', async () => {
        const wrapper = await createSwitchWrapper();

        await save(wrapper);

        expect(mockSave).toHaveBeenCalled();
        expect(mockSaveSystemConfigValues).not.toHaveBeenCalled();
    });

    /** @behavior */
    it('should save a changed value for the sales channel together with the sales channel', async () => {
        const wrapper = await createSwitchWrapper();

        await wrapper.getComponent({ name: 'routed-view' }).vm.$emit('update:store-api-mcp-enabled', true);
        expect(wrapper.getComponent({ name: 'routed-view' }).props('storeApiMcpEnabled')).toBe(true);

        await save(wrapper);

        expect(mockSave).toHaveBeenCalled();
        expect(mockSaveSystemConfigValues).toHaveBeenCalledWith({ [CONFIG_KEY]: true }, SALES_CHANNEL_ID);
    });

    /** @behavior */
    it('should report a value that could not be loaded', async () => {
        mockGetSystemConfigValues.mockRejectedValue(new Error('forbidden'));
        const createNotification = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');

        const wrapper = await createSwitchWrapper();

        expect(createNotification).toHaveBeenCalledWith(
            expect.objectContaining({
                variant: 'error',
                message: 'sw-sales-channel.detail.messageStoreApiMcpLoadError',
            }),
        );
        expect(wrapper.getComponent({ name: 'routed-view' }).props('storeApiMcpEnabled')).toBe(false);

        createNotification.mockRestore();
    });

    /** @behavior */
    it('should report a failed save of the value', async () => {
        mockSaveSystemConfigValues.mockRejectedValue(new Error('forbidden'));
        const createNotification = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');

        const wrapper = await createSwitchWrapper();

        await wrapper.getComponent({ name: 'routed-view' }).vm.$emit('update:store-api-mcp-enabled', true);
        await save(wrapper);

        expect(createNotification).toHaveBeenCalledWith(
            expect.objectContaining({
                variant: 'error',
                message: 'sw-sales-channel.detail.messageStoreApiMcpSaveError',
            }),
        );

        createNotification.mockRestore();
    });
});
