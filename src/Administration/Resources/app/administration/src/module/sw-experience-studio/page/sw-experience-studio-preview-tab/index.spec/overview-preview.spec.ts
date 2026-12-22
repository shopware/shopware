import {
    createWrapper,
    ENTITY,
    field,
    preview,
    previewTabData,
    propOf,
    registerEntityTypeService,
    resetPreviewTabData,
    SALES_CHANNEL,
} from './preview-tab.fixtures';

const deutsch = { id: 'deutsch', name: 'Deutsch', active: true };

function layout(id: string, name: string, rootSource: string) {
    return { id, name, rootSource, layout: [{ id: 'heading', component: 'Sw:Content:Text', heading: name }] };
}

/**
 * The Overview opens the preview with a link that names only the layout, so the preview tab chooses the rest.
 * The behaviour is agreed in specs/content/experience-studio/layout-overview.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/page/sw-experience-studio-preview-tab opened from the Overview', () => {
    beforeAll(() => {
        registerEntityTypeService();
    });

    beforeEach(() => {
        resetPreviewTabData();
        previewTabData.salesChannels = [
            { id: 'madame-pinsel-de', name: 'Madame Pinsel DE', languageId: 'deutsch', languages: [deutsch] },
            { id: 'madame-pinsel-at', name: 'Madame Pinsel AT', languageId: 'deutsch', languages: [deutsch] },
        ];
        previewTabData.products = ['brush', 'canvas', 'easel'];
        previewTabData.landingPages = ['spring-sale', 'black-week'];
    });

    /** @behavior */
    it('starts the preview of a template with a product that uses it and shows what the merchant selects then @spec:ES-OVERVIEW-049', async () => {
        previewTabData.layouts['product-detail-wide'] = {
            ...layout('product-detail-wide', 'Product Detail Wide', 'product'),
            productContentLayouts: [{ productId: 'easel' }, { productId: 'canvas' }],
        };

        const wrapper = await createWrapper({}, 'product-detail-wide');

        expect(wrapper.get('.preview-stub').text()).toBe('Product Detail Wide');
        expect(preview(wrapper).salesChannelId).toBe('madame-pinsel-at');
        expect(['easel', 'canvas']).toContain(preview(wrapper).entityId);
        expect(propOf(field(wrapper, ENTITY), 'entity')).toBe('product');
        expect(propOf(field(wrapper, ENTITY), 'value')).toBe(preview(wrapper).entityId);

        field(wrapper, SALES_CHANNEL)?.vm.$emit('update:value', 'madame-pinsel-de');
        field(wrapper, ENTITY)?.vm.$emit('update:value', 'easel');
        await flushPromises();

        expect(wrapper.get('.preview-stub').text()).toBe('Product Detail Wide');
        expect(preview(wrapper).salesChannelId).toBe('madame-pinsel-de');
        expect(preview(wrapper).entityId).toBe('easel');
    });

    /** @behavior */
    it('starts the preview of a template that nothing uses with a product of the shop @spec:ES-OVERVIEW-049', async () => {
        previewTabData.layouts['product-detail-old'] = layout('product-detail-old', 'Product Detail Old', 'product');

        const wrapper = await createWrapper({}, 'product-detail-old');

        expect(wrapper.get('.preview-stub').text()).toBe('Product Detail Old');
        expect(preview(wrapper).entityType).toBe('product');
        expect(previewTabData.products).toContain(preview(wrapper).entityId);
    });

    /** @behavior */
    it('starts the preview of a page with the landing page that shows it @spec:ES-OVERVIEW-050', async () => {
        previewTabData.layouts['black-week-page'] = {
            ...layout('black-week-page', 'Black Week', 'landing_page'),
            landingPageContentLayouts: [{ landingPageId: 'black-week' }],
        };

        const wrapper = await createWrapper({}, 'black-week-page');

        expect(wrapper.get('.preview-stub').text()).toBe('Black Week');
        expect(preview(wrapper).entityType).toBe('landing_page');
        expect(preview(wrapper).entityId).toBe('black-week');
    });

    /** @behavior */
    it('starts the preview of a page that no landing page shows with a landing page of the shop @spec:ES-OVERVIEW-050', async () => {
        previewTabData.layouts['old-campaign'] = layout('old-campaign', 'Old campaign', 'landing_page');

        const wrapper = await createWrapper({}, 'old-campaign');

        expect(wrapper.get('.preview-stub').text()).toBe('Old campaign');
        expect(preview(wrapper).entityType).toBe('landing_page');
        expect(previewTabData.landingPages).toContain(preview(wrapper).entityId);
    });
});
