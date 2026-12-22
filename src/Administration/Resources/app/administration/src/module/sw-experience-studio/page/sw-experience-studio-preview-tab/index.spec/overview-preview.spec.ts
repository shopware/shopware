import { findDefaultPreviewEntityId } from '../../../util/default-preview-entity.util';
import {
    createInMemoryRepositoryFactory,
    type Row,
    type Tables,
} from '../../../util/default-preview-entity.util.spec/in-memory-repository-factory';
import {
    createWrapper,
    ENTITY,
    field,
    preview,
    propOf,
    registerEntityTypeService,
    resetPreviewTabData,
    SALES_CHANNEL,
} from './preview-tab.fixtures';

const deutsch = { id: 'deutsch', name: 'Deutsch', active: true };
const BOTH_SALES_CHANNELS = ['madame-pinsel-de', 'madame-pinsel-at'];

function layout(id: string, name: string, rootSource: string) {
    return { id, name, rootSource, layout: [{ id: 'heading', component: 'Sw:Content:Text', heading: name }] };
}

/** A product with the sales channels whose shoppers get it. */
function product(id: string, name: string, salesChannelIds = BOTH_SALES_CHANNELS): Row {
    return { id, name, active: true, visibilities: salesChannelIds.map((salesChannelId) => ({ salesChannelId })) };
}

function landingPage(id: string, name: string): Row {
    return { id, name, salesChannels: BOTH_SALES_CHANNELS.map((salesChannelId) => ({ id: salesChannelId })) };
}

/** The products or landing pages that use a layout in all sales channels, as the API lists them. */
function assignments(contentLayoutId: string, usedBy: 'productId' | 'landingPageId', ids: string[]): Row[] {
    return ids.map((id) => ({ id: `${id}-${contentLayoutId}`, [usedBy]: id, salesChannelId: null, contentLayoutId }));
}

/**
 * The shop of the examples, in which "Madame Pinsel AT" is the first sales channel by name. It answers the searches
 * of the preview tab from its rows, so a test fails when the preview tab asks for the wrong product or landing page.
 */
function createShop(tables: Tables) {
    return createInMemoryRepositoryFactory({
        sales_channel: ['de', 'at'].map((country) => ({
            id: `madame-pinsel-${country}`,
            name: `Madame Pinsel ${country.toUpperCase()}`,
            typeId: Shopware.Defaults.storefrontSalesChannelTypeId,
            languageId: 'deutsch',
            languages: [deutsch],
        })),
        product: [product('brush', 'Brush'), product('canvas', 'Canvas'), product('easel', 'Easel')],
        landing_page: [landingPage('spring-sale', 'Spring Sale'), landingPage('black-week', 'Black Week')],
        ...tables,
    });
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
    });

    /** @behavior */
    it('starts the preview of a template with a product that uses it and shows what the merchant selects then @spec:ES-OVERVIEW-049', async () => {
        const shop = createShop({
            content_layout: [
                {
                    ...layout('product-detail-wide', 'Product Detail Wide', 'product'),
                    productContentLayouts: [{ productId: 'easel' }, { productId: 'canvas' }],
                },
            ],
            product_content_layout: assignments('product-detail-wide', 'productId', ['easel', 'canvas']),
        });

        const wrapper = await createWrapper({}, 'product-detail-wide', shop);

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
        const shop = createShop({
            content_layout: [layout('product-detail-old', 'Product Detail Old', 'product')],
        });

        const wrapper = await createWrapper({}, 'product-detail-old', shop);

        expect(wrapper.get('.preview-stub').text()).toBe('Product Detail Old');
        expect(preview(wrapper).entityType).toBe('product');
        expect(['brush', 'canvas', 'easel']).toContain(preview(wrapper).entityId);
    });

    /** @behavior */
    it('starts the preview of a page with the landing page that shows it @spec:ES-OVERVIEW-050', async () => {
        const shop = createShop({
            content_layout: [
                {
                    ...layout('black-week-page', 'Black Week', 'landing_page'),
                    landingPageContentLayouts: [{ landingPageId: 'black-week' }],
                },
            ],
            landing_page_content_layout: assignments('black-week-page', 'landingPageId', ['black-week']),
        });

        const wrapper = await createWrapper({}, 'black-week-page', shop);

        expect(wrapper.get('.preview-stub').text()).toBe('Black Week');
        expect(preview(wrapper).entityType).toBe('landing_page');
        expect(preview(wrapper).entityId).toBe('black-week');
    });

    /** @behavior */
    it('starts the preview of a page that no landing page shows with a landing page of the shop @spec:ES-OVERVIEW-050', async () => {
        const shop = createShop({
            content_layout: [layout('old-campaign', 'Old campaign', 'landing_page')],
        });

        const wrapper = await createWrapper({}, 'old-campaign', shop);

        expect(wrapper.get('.preview-stub').text()).toBe('Old campaign');
        expect(preview(wrapper).entityType).toBe('landing_page');
        expect(['spring-sale', 'black-week']).toContain(preview(wrapper).entityId);
    });

    describe('a template that several products use', () => {
        function createTemplateShop() {
            return createShop({
                content_layout: [
                    {
                        ...layout('product-detail-wide', 'Product Detail Wide', 'product'),
                        productContentLayouts: [{ productId: 'easel' }],
                    },
                ],
                product: [
                    product('easel', 'Easel', ['madame-pinsel-at']),
                    product('brush', 'Brush', ['madame-pinsel-at']),
                    product('apron', 'Apron', ['madame-pinsel-de']),
                ],
                product_content_layout: assignments('product-detail-wide', 'productId', ['easel', 'brush', 'apron']),
            });
        }

        /** @behavior */
        it('starts with the same product as the single editor: the first by name in the sales channel', async () => {
            const shop = createTemplateShop();

            const wrapper = await createWrapper({}, 'product-detail-wide', shop);

            expect(preview(wrapper)).toMatchObject({ salesChannelId: 'madame-pinsel-at', entityId: 'brush' });
            expect(await findDefaultPreviewEntityId(shop, 'product', 'product-detail-wide', 'madame-pinsel-at')).toBe(
                'brush',
            );
        });

        /** @characterization */
        it('still starts with a product that uses the template when the role does not allow the search', async () => {
            const shop = createTemplateShop();
            const { search } = shop.create('product_content_layout') as unknown as { search: jest.Mock };
            search.mockRejectedValue(new Error('Missing privilege'));

            const wrapper = await createWrapper({}, 'product-detail-wide', shop);

            expect(search).toHaveBeenCalled();
            expect(preview(wrapper).entityId).toBe('easel');
        });
    });
});
