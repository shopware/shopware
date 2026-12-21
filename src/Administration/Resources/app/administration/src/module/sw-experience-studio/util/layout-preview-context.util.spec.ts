import { addLayoutPreviewAssignments, resolveLayoutPreviewContext } from './layout-preview-context.util';

/**
 * @sw-package discovery
 */

const { Criteria } = Shopware.Data;

function layoutWith(assignments: Record<string, unknown>): Entity<'content_layout'> {
    return { id: 'summer-sale', ...assignments } as unknown as Entity<'content_layout'>;
}

describe('module/sw-experience-studio/util/layout-preview-context.util', () => {
    /**
     * A template can be assigned to thousands of products, and a preview starts with one of them.
     * @characterization
     */
    it('reads one assignment of each kind with a layout', () => {
        const { associations = {} } = addLayoutPreviewAssignments(new Criteria(1, 1)).parse();

        expect(Object.entries(associations).map(([name, association]) => [name, association.limit])).toEqual([
            ['productContentLayouts', 1],
            ['categoryContentLayouts', 1],
            ['landingPageContentLayouts', 1],
        ]);
    });

    /** @characterization */
    it('previews a layout with the product, category or landing page it is assigned to, in that order', () => {
        const product = { productId: 'easel', salesChannelId: 'storefront' };
        const category = { categoryId: 'summer-shoes', salesChannelId: null };
        const landingPage = { landingPageId: 'black-week' };

        expect(
            resolveLayoutPreviewContext(
                layoutWith({ productContentLayouts: [product], categoryContentLayouts: [category] }),
                [],
            ),
        ).toEqual({ entityType: 'product', entityId: 'easel', salesChannelId: 'storefront' });
        expect(
            resolveLayoutPreviewContext(
                layoutWith({ categoryContentLayouts: [category], landingPageContentLayouts: [landingPage] }),
                [],
            ),
        ).toEqual({ entityType: 'category', entityId: 'summer-shoes', salesChannelId: null });
        expect(resolveLayoutPreviewContext(layoutWith({ landingPageContentLayouts: [landingPage] }), [])).toEqual({
            entityType: 'landing_page',
            entityId: 'black-week',
            salesChannelId: null,
        });
        expect(resolveLayoutPreviewContext(layoutWith({}), [])).toBeNull();
    });
});
