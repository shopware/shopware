import type { PreviewTabSelection } from '../../../util/preview-tab-link.util';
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

    /**
     * The link describes the preview, also when it is opened in a browser tab that already shows the layout.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
     */
    it('shows the preview of another link to the same layout that is opened in the same browser tab @spec:ES-PREVIEW-TAB-006', async () => {
        const wrapper = await createWrapper({
            entityId: 'summer-shoes',
            languageId: 'deutsch',
            salesChannelId: 'storefront-ch',
        });

        await wrapper.setProps({
            selection: {
                entityId: 'winter-boots',
                languageId: 'english',
                viewport: 'tablet-landscape',
                salesChannelId: 'storefront',
            },
        } as Record<string, unknown>);
        await flushPromises();

        expect(wrapper.get('.preview-stub').text()).toBe('Summer Sale');
        expect(preview(wrapper)).toEqual(
            expect.objectContaining({
                entityId: 'winter-boots',
                languageId: 'english',
                viewport: 'tablet-landscape',
                salesChannelId: 'storefront',
            }),
        );
    });

    /**
     * A selection in the toolbar comes back from the route as the link that the tab wrote itself.
     * @characterization
     */
    it('keeps the shown preview when the link changes to the selections the merchant made in the tab', async () => {
        const wrapper = await createWrapper();
        field(wrapper, LANGUAGE)?.vm.$emit('update:model-value', 'deutsch');
        await flushPromises();
        const { query } = (previewTabData.router.replace.mock.lastCall as [{ query: PreviewTabSelection }])[0];
        previewTabData.router.replace.mockClear();
        const shownPreview = wrapper.get('.preview-stub').element;

        await wrapper.setProps({ selection: query } as Record<string, unknown>);
        await flushPromises();

        // A preview that is loaded again is taken off the page first.
        expect(wrapper.get('.preview-stub').element).toBe(shownPreview);
        expect(preview(wrapper).languageId).toBe('deutsch');
        expect(previewTabData.router.replace).not.toHaveBeenCalled();
    });

    /**
     * A template can be assigned to thousands of products, and the preview starts with one of them.
     * @characterization
     */
    it('reads only one assignment of each kind with the layout', async () => {
        await createWrapper();

        expect(previewTabData.layoutReads).toHaveLength(1);
        const { associations = {} } = previewTabData.layoutReads[0].parse();

        expect(Object.entries(associations).map(([name, association]) => [name, association.limit])).toEqual([
            ['productContentLayouts', 1],
            ['categoryContentLayouts', 1],
            ['landingPageContentLayouts', 1],
        ]);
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
