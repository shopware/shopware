import {
    createWrapper,
    field,
    preview,
    previewStub,
    previewTabData,
    propOf,
    registerEntityTypeService,
    requestError,
    resetPreviewTabData,
    SALES_CHANNEL,
} from './preview-tab.fixtures';

/**
 * The behaviour is agreed in specs/content/experience-studio/preview-tab.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/page/sw-experience-studio-preview-tab load failures', () => {
    beforeAll(() => {
        registerEntityTypeService();
    });

    let notify: jest.SpyInstance;

    beforeEach(() => {
        resetPreviewTabData();
        notify = jest.spyOn(Shopware.Store.get('notification'), 'createNotification').mockReturnValue(null);
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    function notifications() {
        return (notify.mock.calls as Array<[{ variant: string; message: string }]>).map(([notification]) => ({
            variant: notification.variant,
            message: notification.message,
        }));
    }

    /** @behavior */
    it('says that the preview could not be loaded and shows it after a retry @spec:ES-PREVIEW-TAB-029', async () => {
        previewTabData.layoutReadError = requestError(500);
        const wrapper = await createWrapper();

        expect(wrapper.find('.sw-experience-studio-preview-tab__load-error').exists()).toBe(true);
        expect(wrapper.find('.sw-experience-studio-preview-tab__not-found').exists()).toBe(false);
        expect(wrapper.findComponent(previewStub).exists()).toBe(false);

        previewTabData.layoutReadError = null;
        await wrapper.get('.sw-experience-studio-preview-tab__load-error button').trigger('click');
        await flushPromises();

        expect(wrapper.find('.sw-experience-studio-preview-tab__load-error').exists()).toBe(false);
        expect(wrapper.get('.preview-stub').text()).toBe('Summer Sale');
    });

    /** @behavior */
    it('says that the preview could not be loaded when the sales channel cannot be read @spec:ES-PREVIEW-TAB-029', async () => {
        previewTabData.salesChannelReadError = new Error('Network Error');
        const wrapper = await createWrapper();

        expect(wrapper.find('.sw-experience-studio-preview-tab__load-error').exists()).toBe(true);
        expect(wrapper.find('.sw-experience-studio-preview-tab__no-sales-channel').exists()).toBe(false);
        expect(wrapper.findComponent(previewStub).exists()).toBe(false);
    });

    /**
     * The shown preview is still valid, so it stays. A frame of the Experience Studio reports a failed change the same way.
     * @characterization
     */
    it('keeps the shown preview and says so when the selected sales channel cannot be read', async () => {
        const wrapper = await createWrapper({ salesChannelId: 'storefront' });
        previewTabData.router.replace.mockClear();
        previewTabData.salesChannelReadError = new Error('Network Error');

        field(wrapper, SALES_CHANNEL)?.vm.$emit('update:value', 'storefront-ch');
        await flushPromises();

        expect(notifications()).toEqual([
            { variant: 'error', message: 'sw-experience-studio.detail.toolbar.previewLanguageLoadError' },
        ]);
        expect(wrapper.find('.sw-experience-studio-preview-tab__load-error').exists()).toBe(false);
        expect(preview(wrapper).salesChannelId).toBe('storefront');
        expect(propOf(field(wrapper, SALES_CHANNEL), 'value')).toBe('storefront');
        expect(previewTabData.router.replace).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('shows the sales channel that the merchant selects again after it could not be read', async () => {
        const wrapper = await createWrapper({ salesChannelId: 'storefront' });
        previewTabData.salesChannelReadError = new Error('Network Error');
        field(wrapper, SALES_CHANNEL)?.vm.$emit('update:value', 'storefront-ch');
        await flushPromises();

        previewTabData.salesChannelReadError = null;
        field(wrapper, SALES_CHANNEL)?.vm.$emit('update:value', 'storefront-ch');
        await flushPromises();

        expect(wrapper.find('.sw-experience-studio-preview-tab__load-error').exists()).toBe(false);
        expect(preview(wrapper).salesChannelId).toBe('storefront-ch');
        expect(previewTabData.router.replace).toHaveBeenLastCalledWith({
            query: {
                entityId: 'summer-shoes',
                languageId: 'deutsch',
                viewport: 'desktop',
                salesChannelId: 'storefront-ch',
            },
        });
    });

    /** @behavior */
    it('says that the preview could not be loaded when the entity types cannot be read @spec:ES-PREVIEW-TAB-029', async () => {
        previewTabData.entityTypeReadError = new Error('Network Error');
        const wrapper = await createWrapper();

        expect(wrapper.find('.sw-experience-studio-preview-tab__load-error').exists()).toBe(true);
        expect(wrapper.findComponent(previewStub).exists()).toBe(false);

        previewTabData.entityTypeReadError = null;
        await wrapper.get('.sw-experience-studio-preview-tab__load-error button').trigger('click');
        await flushPromises();

        expect(wrapper.get('.preview-stub').text()).toBe('Summer Sale');
    });

    /** A malformed layout ID in a link is rejected as a bad request. @characterization */
    it('shows "Layout not found" for a link whose layout ID is malformed', async () => {
        previewTabData.layoutReadError = requestError(400);
        const wrapper = await createWrapper({}, 'not-a-layout-id');

        expect(wrapper.find('.sw-experience-studio-preview-tab__not-found').exists()).toBe(true);
        expect(wrapper.find('.sw-experience-studio-preview-tab__load-error').exists()).toBe(false);
    });
});
