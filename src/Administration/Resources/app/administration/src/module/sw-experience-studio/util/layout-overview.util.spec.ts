import {
    getAvailableViews,
    getDefaultSort,
    isLayoutOverviewSortField,
    isLayoutOverviewView,
    joinSalesChannelNames,
    parseColumns,
    parseFilter,
    serializeFilter,
} from './layout-overview.util';

/**
 * The behaviour is agreed in specs/content/experience-studio/layout-overview.md. The server lists the items of a view,
 * see LayoutOverviewListingTest; the Overview decides which views it offers and the sort order it asks for.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/util/layout-overview.util', () => {
    /** @behavior */
    it('has the view Unused only while an item is unused @spec:ES-OVERVIEW-002', () => {
        const counts = { all: 3, product: 1, category: 1, landing_page: 1, unused: 0 };

        expect(getAvailableViews(counts)).toEqual([
            'all',
            'product',
            'category',
            'landing_page',
        ]);
        expect(getAvailableViews({ ...counts, all: 4, product: 2, unused: 1 })).toEqual([
            'all',
            'product',
            'category',
            'landing_page',
            'unused',
        ]);
    });

    /** @behavior */
    it('starts each view with the latest edit and Unused with the oldest edit @spec:ES-OVERVIEW-011', () => {
        expect(getDefaultSort('product')).toEqual({ field: 'lastEdit', direction: 'desc' });
        expect(getDefaultSort('all')).toEqual({ field: 'lastEdit', direction: 'desc' });
        expect(getDefaultSort('unused')).toEqual({ field: 'lastEdit', direction: 'asc' });
    });

    /** @characterization */
    it('accepts only known views and sort fields', () => {
        expect(isLayoutOverviewView('landing_page')).toBe(true);
        expect(isLayoutOverviewView('labels')).toBe(false);
        expect(isLayoutOverviewSortField('usage')).toBe(true);
        expect(isLayoutOverviewSortField(undefined)).toBe(false);
    });

    /** @characterization */
    it('reads the filters and the columns from the query and leaves out what it does not know', () => {
        const filter = parseFilter({ kinds: 'landing_page,labels,product', statuses: 'draft', recent: '1', unused: 'yes' });

        expect(filter).toEqual({
            kinds: ['product', 'landing_page'],
            statuses: [],
            recent: true,
            unused: false,
            inWorkspace: false,
            labels: [],
        });
        expect(parseFilter({ labels: `${'a'.repeat(32)},legal`, inWorkspace: '1' })).toMatchObject({
            inWorkspace: true,
            labels: ['a'.repeat(32)],
        });
        expect(serializeFilter(filter)).toEqual({
            kinds: 'product,landing_page',
            statuses: undefined,
            recent: '1',
            unused: undefined,
        });
        expect(parseColumns(undefined)).toEqual([
            'status',
            'lastEdit',
            'usage',
            'kind',
            'labels',
            'workspaces',
            'created',
        ]);
        expect(parseColumns('created,name,status')).toEqual(['status', 'created']);
        expect(parseColumns('none')).toEqual([]);
    });

    /** @behavior */
    it('names the sales channels only when the user may read each of them', () => {
        expect(
            joinSalesChannelNames([
                { name: 'Madame Pinsel B2B' },
                { name: 'Storefront' },
            ]),
        ).toBe('Madame Pinsel B2B, Storefront');
        expect(
            joinSalesChannelNames([
                { name: 'Madame Pinsel B2B' },
                { name: null },
            ]),
        ).toBeNull();
        expect(joinSalesChannelNames([])).toBe('');
    });
});
