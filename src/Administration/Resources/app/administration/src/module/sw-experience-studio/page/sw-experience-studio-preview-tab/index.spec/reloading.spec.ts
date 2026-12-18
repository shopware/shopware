import {
    createWrapper,
    field,
    LANGUAGE,
    preview,
    previewTabData,
    propOf,
    registerEntityTypeService,
    resetPreviewTabData,
    SALES_CHANNEL,
} from './preview-tab.fixtures';

describe('module/sw-experience-studio/page/sw-experience-studio-preview-tab reloading', () => {
    beforeAll(() => {
        registerEntityTypeService();
    });

    beforeEach(() => {
        resetPreviewTabData();
    });

    /**
     * The route keeps the page component when a link to another layout is opened in the same browser tab.
     * @characterization
     */
    it('shows the other layout with its own selections when the link changes to another layout', async () => {
        const wrapper = await createWrapper({ languageId: 'deutsch', entityId: 'winter-boots' });
        previewTabData.router.replace.mockClear();

        await wrapper.setProps({ layoutId: 'about-us', selection: {} } as Record<string, unknown>);
        await flushPromises();

        expect(wrapper.get('.preview-stub').text()).toBe('About us');
        expect(preview(wrapper).languageId).toBe('english');
        expect(preview(wrapper).entityId).toBeNull();
        expect(previewTabData.router.replace).toHaveBeenLastCalledWith({
            query: { languageId: 'english', viewport: 'desktop', salesChannelId: 'storefront' },
        });
    });

    /** @characterization */
    it('keeps the sales channel the merchant selected last when the answers arrive out of order', async () => {
        const wrapper = await createWrapper({ salesChannelId: 'storefront' });
        previewTabData.salesChannels.push({
            id: 'storefront-fr',
            name: 'Storefront FR',
            languageId: 'francais',
            languages: [{ id: 'francais', name: 'Français', active: true }],
        });
        let answerFirst!: () => void;
        previewTabData.salesChannelReadGates['storefront-ch'] = new Promise<void>((resolve) => {
            answerFirst = resolve;
        });

        field(wrapper, SALES_CHANNEL)?.vm.$emit('update:value', 'storefront-ch');
        field(wrapper, SALES_CHANNEL)?.vm.$emit('update:value', 'storefront-fr');
        await flushPromises();
        answerFirst();
        await flushPromises();

        expect(preview(wrapper).salesChannelId).toBe('storefront-fr');
        expect(propOf(field(wrapper, LANGUAGE), 'modelValue')).toBe('francais');
        expect(previewTabData.router.replace).toHaveBeenLastCalledWith({
            query: {
                entityId: 'summer-shoes',
                languageId: 'francais',
                viewport: 'desktop',
                salesChannelId: 'storefront-fr',
            },
        });
    });
});
