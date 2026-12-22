import { findDefaultPreviewEntityId } from './default-preview-entity.util';
import {
    createInMemoryRepositoryFactory,
    type Tables,
} from './default-preview-entity.util.spec/in-memory-repository-factory';

const LAYOUT_ID = 'product-detail-wide';

function shop(tables: Tables = {}): Tables {
    return {
        sales_channel: [
            { id: 'channel-at', name: 'Madame Pinsel AT', navigationCategoryId: 'home-at' },
            { id: 'channel-de', name: 'Madame Pinsel DE', navigationCategoryId: 'home-de' },
        ],
        product: [
            {
                id: 'easel',
                name: 'Easel',
                active: true,
                visibilities: [{ salesChannelId: 'channel-at' }, { salesChannelId: 'channel-de' }],
            },
            {
                id: 'brush',
                name: 'Brush',
                active: true,
                visibilities: [{ salesChannelId: 'channel-at' }, { salesChannelId: 'channel-de' }],
            },
            { id: 'canvas', name: 'Canvas', active: true, visibilities: [{ salesChannelId: 'channel-de' }] },
            { id: 'apron', name: 'Apron', active: true, visibilities: [] },
        ],
        ...tables,
    };
}

/** A category that the Storefront shows as a page of its own. */
function category(id: string, name: string, path: string | null) {
    return { id, name, path, active: true, type: 'page' };
}

function productAssignment(productId: string, salesChannelId: string | null, contentLayoutId = LAYOUT_ID) {
    return { id: `${productId}-${salesChannelId ?? 'all'}`, productId, salesChannelId, contentLayoutId };
}

/**
 * The preview of the single editor starts with the product, category or landing page that the preview of the
 * Overview shows first, see rule R5 of the single layout editor and rule R11 of the layout overview.
 * @behavior
 * @see specs/content/experience-studio/layout-single-editor.md
 * @seeException The decision is the agreed spec ES-SINGLE-EDITOR, which no GitHub thread holds.
 */
describe('src/module/sw-experience-studio/util/default-preview-entity.util', () => {
    /** @behavior */
    it('starts with the product whose name is first of those that use the template in the sales channel', async () => {
        const repositoryFactory = createInMemoryRepositoryFactory(
            shop({
                product_content_layout: [
                    productAssignment('easel', null),
                    productAssignment('canvas', 'channel-de'),
                    productAssignment('brush', 'channel-de', 'product-detail-old'),
                ],
            }),
        );

        expect(await findDefaultPreviewEntityId(repositoryFactory, 'product', LAYOUT_ID, 'channel-at')).toBe('easel');
        expect(await findDefaultPreviewEntityId(repositoryFactory, 'product', LAYOUT_ID, 'channel-de')).toBe('canvas');
    });

    /** @behavior */
    it('skips an assigned product that shoppers do not get in the sales channel', async () => {
        const repositoryFactory = createInMemoryRepositoryFactory(
            shop({ product_content_layout: [productAssignment('canvas', null), productAssignment('easel', null)] }),
        );

        expect(await findDefaultPreviewEntityId(repositoryFactory, 'product', LAYOUT_ID, 'channel-at')).toBe('easel');
    });

    /** @behavior */
    it('starts with a product that uses the template in a different sales channel when none of the sales channel does', async () => {
        const assignedInGermany = createInMemoryRepositoryFactory(
            shop({ product_content_layout: [productAssignment('canvas', 'channel-de')] }),
        );
        const visibleInGermany = createInMemoryRepositoryFactory(
            shop({ product_content_layout: [productAssignment('canvas', null)] }),
        );

        expect(await findDefaultPreviewEntityId(assignedInGermany, 'product', LAYOUT_ID, 'channel-at')).toBe('canvas');
        expect(await findDefaultPreviewEntityId(visibleInGermany, 'product', LAYOUT_ID, 'channel-at')).toBe('canvas');
        expect(await findDefaultPreviewEntityId(assignedInGermany, 'product', LAYOUT_ID, null)).toBe('canvas');
    });

    /** @behavior */
    it('starts with the first product of the sales channel by name when nothing uses the template', async () => {
        const repositoryFactory = createInMemoryRepositoryFactory(shop());

        expect(await findDefaultPreviewEntityId(repositoryFactory, 'product', LAYOUT_ID, 'channel-at')).toBe('brush');
        expect(await findDefaultPreviewEntityId(repositoryFactory, 'product', LAYOUT_ID, null)).toBe('apron');
    });

    /** @behavior */
    it('starts with a category of the navigation of the sales channel', async () => {
        const repositoryFactory = createInMemoryRepositoryFactory(
            shop({
                category: [
                    category('home-at', 'Startseite', null),
                    category('brushes', 'Brushes', '|home-at|'),
                    category('acrylics', 'Acrylics', '|home-de|'),
                    category('oils', 'Oils', '|home-at|brushes|'),
                ],
                category_content_layout: [
                    { id: 'oils-assignment', categoryId: 'oils', salesChannelId: null, contentLayoutId: 'category-grid' },
                    {
                        id: 'acrylics-assignment',
                        categoryId: 'acrylics',
                        salesChannelId: null,
                        contentLayoutId: 'category-grid',
                    },
                ],
            }),
        );

        expect(await findDefaultPreviewEntityId(repositoryFactory, 'category', 'category-grid', 'channel-at')).toBe('oils');
        expect(await findDefaultPreviewEntityId(repositoryFactory, 'category', 'category-list', 'channel-at')).toBe(
            'brushes',
        );
    });

    describe('a page', () => {
        function createPages() {
            return createInMemoryRepositoryFactory(
                shop({
                    landing_page: [
                        { id: 'black-week-outlet', name: 'Black Week Outlet', salesChannels: [{ id: 'channel-de' }] },
                        { id: 'black-week', name: 'Black Week', salesChannels: [{ id: 'channel-de' }] },
                        { id: 'summer-sale', name: 'Summer sale', salesChannels: [{ id: 'channel-at' }] },
                        { id: 'winter-sale', name: 'Winter sale', active: false, salesChannels: [] },
                    ],
                    landing_page_content_layout: [
                        { id: 'a', landingPageId: 'black-week-outlet', salesChannelId: null, contentLayoutId: 'black-week' },
                        { id: 'b', landingPageId: 'black-week', salesChannelId: null, contentLayoutId: 'black-week' },
                        { id: 'c', landingPageId: 'winter-sale', salesChannelId: null, contentLayoutId: 'winter-sale' },
                    ],
                }),
            );
        }

        /** @behavior */
        it('starts with the landing page that shows the page in the sales channel', async () => {
            expect(await findDefaultPreviewEntityId(createPages(), 'landing_page', 'black-week', 'channel-de')).toBe(
                'black-week',
            );
        });

        /** @behavior */
        it('starts with a landing page that shows the page in a different sales channel, not with one that does not show it', async () => {
            expect(await findDefaultPreviewEntityId(createPages(), 'landing_page', 'black-week', 'channel-at')).toBe(
                'black-week',
            );
        });

        /** @behavior */
        it('starts with the landing page of a new page, which is not active and in no sales channel', async () => {
            expect(await findDefaultPreviewEntityId(createPages(), 'landing_page', 'winter-sale', 'channel-at')).toBe(
                'winter-sale',
            );
        });

        /** @behavior */
        it('starts with the first landing page of the sales channel by name when no landing page shows the page', async () => {
            expect(await findDefaultPreviewEntityId(createPages(), 'landing_page', 'old-campaign', 'channel-at')).toBe(
                'summer-sale',
            );
        });
    });

    /** @behavior */
    it('does not start with a product that is not active', async () => {
        const tables = shop({
            product_content_layout: [productAssignment('brush', null), productAssignment('easel', null)],
        });
        Object.assign(tables.product.find((product) => product.id === 'brush') ?? {}, { active: false });
        const repositoryFactory = createInMemoryRepositoryFactory(tables);

        expect(await findDefaultPreviewEntityId(repositoryFactory, 'product', LAYOUT_ID, 'channel-at')).toBe('easel');
        expect(await findDefaultPreviewEntityId(repositoryFactory, 'product', 'product-detail-old', 'channel-at')).toBe(
            'easel',
        );
    });

    /** @behavior */
    it('does not start with a category that is a folder, a link or not active', async () => {
        const repositoryFactory = createInMemoryRepositoryFactory(
            shop({
                category: [
                    category('home-at', 'Startseite', null),
                    { ...category('campaigns', 'Campaigns', '|home-at|'), type: 'folder' },
                    { ...category('catalogue', 'Catalogue', '|home-at|'), type: 'link' },
                    { ...category('drafts', 'Drafts', '|home-at|'), active: false },
                    category('easels', 'Easels', '|home-at|'),
                ],
                category_content_layout: [
                    { id: 'a', categoryId: 'campaigns', salesChannelId: null, contentLayoutId: 'category-grid' },
                    { id: 'b', categoryId: 'drafts', salesChannelId: null, contentLayoutId: 'category-grid' },
                    { id: 'c', categoryId: 'home-at', salesChannelId: null, contentLayoutId: 'category-grid' },
                ],
            }),
        );

        expect(await findDefaultPreviewEntityId(repositoryFactory, 'category', 'category-grid', 'channel-at')).toBe(
            'home-at',
        );
        expect(await findDefaultPreviewEntityId(repositoryFactory, 'category', 'category-list', 'channel-at')).toBe(
            'easels',
        );
    });

    /** @behavior */
    it('starts without a product, category or landing page when the item needs none or the sales channel has none', async () => {
        const repositoryFactory = createInMemoryRepositoryFactory(shop({ product: [], category: [] }));

        expect(await findDefaultPreviewEntityId(repositoryFactory, null, LAYOUT_ID, 'channel-at')).toBeNull();
        expect(await findDefaultPreviewEntityId(repositoryFactory, 'section', LAYOUT_ID, 'channel-at')).toBeNull();
        expect(await findDefaultPreviewEntityId(repositoryFactory, 'product', LAYOUT_ID, 'channel-at')).toBeNull();
        expect(await findDefaultPreviewEntityId(repositoryFactory, 'category', LAYOUT_ID, 'missing-channel')).toBeNull();
    });
});
