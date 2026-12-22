import {
    createWrapper,
    DESKTOP,
    ENTITY,
    field,
    fields,
    LANGUAGE,
    preview,
    previewStub,
    previewTabData,
    pressedViewport,
    propOf,
    registerEntityTypeService,
    resetPreviewTabData,
    SALES_CHANNEL,
    viewportButton,
    viewportButtons,
    viewportLabels,
    VIEWPORTS,
} from './index.spec/preview-tab.fixtures';

/**
 * The behaviour is agreed in specs/content/experience-studio/preview-tab.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/page/sw-experience-studio-preview-tab', () => {
    beforeAll(() => {
        registerEntityTypeService();
    });

    beforeEach(() => {
        resetPreviewTabData();
    });

    /** @behavior */
    it('shows only the page and one toolbar with the preview selections @spec:ES-PREVIEW-TAB-002', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.findAll('[role="toolbar"]')).toHaveLength(1);
        expect(
            fields(wrapper)
                .map((item) => propOf(item, 'label'))
                .sort(),
        ).toEqual(
            [
                ENTITY,
                LANGUAGE,
                SALES_CHANNEL,
            ].sort(),
        );
        expect(wrapper.findAll('button').map((button) => button.attributes('aria-label'))).toEqual(VIEWPORTS);
        expect(preview(wrapper).interactionMode).toBe('view');
    });

    /** @behavior */
    it('shows the saved state of the layout @spec:ES-PREVIEW-TAB-003', async () => {
        const wrapper = await createWrapper();

        expect(preview(wrapper).layout).toEqual({ ...previewTabData.layouts['summer-sale'], liveRevisionId: null });
        expect(wrapper.get('.preview-stub').text()).toBe('Summer Sale');
    });

    /** @behavior */
    it('shows a newly saved state only after a reload @spec:ES-PREVIEW-TAB-004', async () => {
        const openTab = await createWrapper();
        previewTabData.layouts['summer-sale'].layout[0].heading = 'Summer Sale -50%';
        await flushPromises();

        expect(openTab.get('.preview-stub').text()).toBe('Summer Sale');

        const reloadedTab = await createWrapper();

        expect(reloadedTab.get('.preview-stub').text()).toBe('Summer Sale -50%');
    });

    /** @behavior */
    it('shows the preview that the link describes @spec:ES-PREVIEW-TAB-005 @spec:ES-PREVIEW-TAB-006', async () => {
        const wrapper = await createWrapper({
            entityId: 'winter-boots',
            languageId: 'english',
            viewport: 'tablet-landscape',
            salesChannelId: 'storefront',
        });

        expect(preview(wrapper)).toEqual(
            expect.objectContaining({
                entityType: 'category',
                entityId: 'winter-boots',
                languageId: 'english',
                viewport: 'tablet-landscape',
                salesChannelId: 'storefront',
            }),
        );
    });

    /** @behavior */
    it('keeps changed selections in the link without touching anything else @spec:ES-PREVIEW-TAB-005 @spec:ES-PREVIEW-TAB-007', async () => {
        const wrapper = await createWrapper({
            entityId: 'summer-shoes',
            languageId: 'deutsch',
            viewport: 'mobile',
            salesChannelId: 'storefront',
        });
        previewTabData.router.replace.mockClear();

        field(wrapper, ENTITY)?.vm.$emit('update:value', 'winter-boots');
        field(wrapper, LANGUAGE)?.vm.$emit('update:model-value', 'english');
        await flushPromises();

        expect(preview(wrapper)).toEqual(expect.objectContaining({ entityId: 'winter-boots', languageId: 'english' }));
        expect(previewTabData.router.replace).toHaveBeenLastCalledWith({
            query: {
                entityId: 'winter-boots',
                languageId: 'english',
                viewport: 'mobile',
                salesChannelId: 'storefront',
            },
        });
    });

    /** @behavior */
    it('offers Mobile, Tablet and Desktop @spec:ES-PREVIEW-TAB-010 @spec:ES-PREVIEW-TAB-025', async () => {
        const wrapper = await createWrapper({ viewport: 'mobile' });

        expect(viewportLabels(wrapper)).toEqual(VIEWPORTS);
        expect(pressedViewport(wrapper)).toEqual(['sw-experience-studio.detail.toolbar.viewportMobile']);
    });

    /** @behavior */
    it('starts at Desktop when the link names no viewport @spec:ES-PREVIEW-TAB-026', async () => {
        const wrapper = await createWrapper();

        expect(pressedViewport(wrapper)).toEqual([DESKTOP]);
        expect(wrapper.get('.sw-experience-studio-preview-tab__viewport-frame').attributes('style')).toBe('width: 100%;');
    });

    /** @behavior */
    it('falls back to Desktop for a viewport that the preview does not offer @spec:ES-PREVIEW-TAB-030', async () => {
        const wrapper = await createWrapper({ viewport: 'widescreen', languageId: 'deutsch', salesChannelId: 'storefront' });

        expect(pressedViewport(wrapper)).toEqual([DESKTOP]);
        expect(preview(wrapper)).toEqual(
            expect.objectContaining({ viewport: 'desktop', languageId: 'deutsch', salesChannelId: 'storefront' }),
        );
    });

    /** @behavior */
    it('renders a fixed viewport at its width @spec:ES-PREVIEW-TAB-010', async () => {
        const wrapper = await createWrapper({ viewport: 'mobile' });

        expect(wrapper.get('.sw-experience-studio-preview-tab__viewport-frame').attributes('style')).toBe('width: 375px;');
    });

    /** @behavior */
    it('follows the width of the browser tab at Desktop @spec:ES-PREVIEW-TAB-025', async () => {
        const wrapper = await createWrapper({ viewport: 'mobile' });

        await viewportButton(wrapper, DESKTOP).trigger('click');
        await flushPromises();

        expect((previewTabData.router.replace.mock.lastCall as [{ query: { viewport: string } }])[0].query.viewport).toBe(
            'desktop',
        );
        expect(wrapper.get('.sw-experience-studio-preview-tab__viewport-frame').attributes('style')).toBe('width: 100%;');
    });

    /** @behavior */
    it('has no entity selection for a layout without a page entity @spec:ES-PREVIEW-TAB-011', async () => {
        const wrapper = await createWrapper({}, 'about-us');

        expect(field(wrapper, ENTITY)).toBeNull();
        expect(field(wrapper, LANGUAGE)).not.toBeNull();
        expect(viewportButtons(wrapper)).toHaveLength(3);
        expect(field(wrapper, SALES_CHANNEL)).not.toBeNull();
    });

    /** @behavior */
    it('offers the languages of the selected sales channel @spec:ES-PREVIEW-TAB-012', async () => {
        const wrapper = await createWrapper({ languageId: 'deutsch', salesChannelId: 'storefront' });

        field(wrapper, SALES_CHANNEL)?.vm.$emit('update:value', 'storefront-ch');
        await flushPromises();

        expect(propOf(field(wrapper, LANGUAGE), 'options')).toEqual([
            { value: 'deutsch', label: 'Deutsch' },
            { value: 'francais', label: 'Français' },
        ]);
        expect(preview(wrapper)).toEqual(
            expect.objectContaining({ salesChannelId: 'storefront-ch', languageId: 'deutsch' }),
        );
    });

    /** @behavior */
    it('falls back to the first entity when the linked one was deleted @spec:ES-PREVIEW-TAB-015', async () => {
        previewTabData.categories = ['summer-shoes'];
        const createNotification = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
        const wrapper = await createWrapper({
            entityId: 'winter-boots',
            languageId: 'english',
            viewport: 'tablet-landscape',
            salesChannelId: 'storefront',
        });

        expect(preview(wrapper)).toEqual(
            expect.objectContaining({
                entityId: 'summer-shoes',
                languageId: 'english',
                viewport: 'tablet-landscape',
                salesChannelId: 'storefront',
            }),
        );
        expect(createNotification).not.toHaveBeenCalled();
    });

    /** @behavior */
    it('falls back to the default language of the sales channel @spec:ES-PREVIEW-TAB-016', async () => {
        const wrapper = await createWrapper({ languageId: 'francais', salesChannelId: 'storefront' });

        expect(preview(wrapper)).toEqual(expect.objectContaining({ languageId: 'english', salesChannelId: 'storefront' }));
    });

    /** @behavior */
    it('falls back to the first sales channel with a Storefront @spec:ES-PREVIEW-TAB-017', async () => {
        const wrapper = await createWrapper({ salesChannelId: 'storefront-spring-campaign' });

        expect(preview(wrapper).salesChannelId).toBe('storefront');
    });

    /** @behavior */
    it('shows a message instead of a preview for a deleted layout @spec:ES-PREVIEW-TAB-018', async () => {
        delete previewTabData.layouts['summer-sale'];
        const wrapper = await createWrapper();

        expect(wrapper.find('.sw-experience-studio-preview-tab__not-found').exists()).toBe(true);
        expect(wrapper.findComponent(previewStub).exists()).toBe(false);
    });

    /** @behavior */
    it('shows an empty state without a sales channel with a Storefront @spec:ES-PREVIEW-TAB-022', async () => {
        previewTabData.salesChannels = [];
        const wrapper = await createWrapper();

        expect(wrapper.find('.sw-experience-studio-preview-tab__no-sales-channel').exists()).toBe(true);
        expect(wrapper.findComponent(previewStub).exists()).toBe(false);
        expect(propOf(field(wrapper, SALES_CHANNEL), 'value')).toBeNull();
    });

    /** @behavior */
    it('names the layout in the title of the browser tab @spec:ES-PREVIEW-TAB-023', async () => {
        await createWrapper();

        expect(document.title).toContain('Summer Sale');
    });

    /** @behavior */
    it('names another layout in the title of its browser tab @spec:ES-PREVIEW-TAB-023', async () => {
        await createWrapper({}, 'about-us');

        expect(document.title).toContain('About us');
    });

    /** A frame of the Experience Studio falls back the same way, so both start with the same sales channel. @characterization */
    it('falls back to the first sales channel with a Storefront when the linked one has no active language', async () => {
        previewTabData.salesChannels[1].languages = previewTabData.salesChannels[1].languages.map((language) => ({
            ...language,
            active: false,
        }));
        const wrapper = await createWrapper({ salesChannelId: 'storefront-ch', languageId: 'deutsch' });

        expect(preview(wrapper)).toEqual(expect.objectContaining({ salesChannelId: 'storefront', languageId: 'deutsch' }));
        expect(propOf(field(wrapper, LANGUAGE), 'options')).toEqual([
            { value: 'deutsch', label: 'Deutsch' },
            { value: 'english', label: 'English' },
        ]);
    });
});
