import type { LocationQuery } from 'vue-router';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';
import { mountOverview, OVERVIEW_ITEMS, overviewItem } from './overview-page.fixtures';

const { summerSale, inspiration, productDetail } = OVERVIEW_ITEMS;
const blackWeek = overviewItem({
    name: 'Black Week Sale',
    status: 'unpublished_changes',
    lastEditedAt: '2026-12-04T10:00:00.000+00:00',
});

/** Mounts the Overview with its filter menu, and adds the actions and queries of the filters and the columns. */
async function mountWithFilters(items: ContentSystemLayoutOverviewItem[], query: LocationQuery = {}) {
    const view = await mountOverview({ items, query, parts: ['sw-experience-studio-overview-filter-menu'] });

    return {
        ...view,
        pills: () =>
            view.wrapper
                .findAll('.sw-experience-studio-overview-filter-pills__pill')
                .map((pill) => pill.attributes('data-pill')),
        columns: () => view.wrapper.findAll('thead th[data-column-head]').map((head) => head.attributes('data-column-head')),
        filter: (key: string) => view.click(`[data-filter="${key}"]`),
        removePill: (key: string) => view.click(`[data-pill="${key}"] button`),
        toggleColumn: (key: string) => view.click(`[data-column-option="${key}"]`),
        sortBy: (column: string) => view.click(`.sw-experience-studio-overview-table__column-sort[data-column="${column}"]`),
        reset: () => view.click('.sw-experience-studio-overview-toolbar__reset'),
        hasReset: () => view.wrapper.find('.sw-experience-studio-overview-toolbar__reset').exists(),
        hasSaveView: () => view.wrapper.find('.sw-experience-studio-overview-toolbar__save-view').exists(),
    };
}

/**
 * The filters and the columns of the Overview, see the rules R2, R12, R13 and R14 of
 * specs/content/experience-studio/layout-overview.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/page/sw-experience-studio-overview filters', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /**
     * The Admin half of the example: the page sends the values of the filters and shows the items of the answer. The
     * PHP tests of the listing verify which items the filters list.
     * @behavior
     */
    it('shows more items for two values of one filter and fewer items for two filters @spec:ES-OVERVIEW-016', async () => {
        const view = await mountWithFilters([
            summerSale,
            inspiration,
            blackWeek,
            productDetail,
            overviewItem({ name: 'Category', kind: 'category' }),
        ]);

        expect(view.hasReset()).toBe(false);
        expect(view.hasSaveView()).toBe(false);

        await view.filter('kinds-landing_page');
        await view.filter('kinds-product');

        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ kinds: ['product', 'landing_page'], statuses: [] }),
        );
        expect(view.listedNames().sort()).toEqual([
            'Black Week Sale',
            'Inspiration',
            'Product Detail',
            'Summer sale',
        ]);
        expect(view.hasReset()).toBe(true);
        expect(view.hasSaveView()).toBe(true);

        await view.filter('statuses-published');

        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ kinds: ['product', 'landing_page'], statuses: ['published'] }),
        );
        expect(view.listedNames().sort()).toEqual(['Inspiration', 'Product Detail', 'Summer sale']);
        expect(view.pills()).toEqual(['kinds-product', 'kinds-landing_page', 'statuses-published']);

        await view.removePill('kinds-landing_page');

        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ kinds: ['product'], statuses: ['published'] }),
        );
        expect(view.listedNames()).toEqual(['Product Detail']);

        await view.reset();

        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ kinds: [], statuses: [] }),
        );
        expect(view.pills()).toEqual([]);
        expect(view.listedNames()).toHaveLength(5);
        expect(view.hasReset()).toBe(false);
        expect(view.hasSaveView()).toBe(false);
    });

    /**
     * The page sends the flags of the filters and shows the items of the answer. The PHP tests of the listing verify
     * which items the flags list.
     * @behavior
     */
    it('filters by the last 7 days and by unused items', async () => {
        const recent = overviewItem({ name: 'Recent', lastEditedAt: new Date(Date.now() - 2 * 86400000).toISOString() });
        const old = overviewItem({
            name: 'Old',
            unused: true,
            lastEditedAt: new Date(Date.now() - 9 * 86400000).toISOString(),
        });
        const view = await mountWithFilters([recent, old]);

        await view.filter('recent');

        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ recent: true, unused: false }),
        );
        expect(view.listedNames()).toEqual(['Recent']);

        await view.filter('unused');

        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ recent: true, unused: true }),
        );
        expect(view.listedNames()).toEqual([]);
        expect(view.wrapper.get('.sw-experience-studio-overview__no-match').text()).toContain(
            'sw-experience-studio.overview.filter.empty.headline',
        );

        await view.removePill('recent');

        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ recent: false, unused: true }),
        );
        expect(view.listedNames()).toEqual(['Old']);
    });

    /** @behavior */
    it('offers no filter for what the view sets already', async () => {
        const view = await mountWithFilters([summerSale, overviewItem({ name: 'Old', unused: true })], {
            view: 'landing_page',
        });

        expect(view.wrapper.find('[data-filter="kinds-product"]').exists()).toBe(false);
        expect(view.wrapper.find('[data-filter="statuses-published"]').exists()).toBe(true);

        await view.selectView('unused');

        expect(view.wrapper.find('[data-filter="unused"]').exists()).toBe(false);
        expect(view.wrapper.find('[data-filter="kinds-product"]').exists()).toBe(true);
    });

    /**
     * The Admin half of the example: the back button restores the route, and the page asks for the list of the route
     * again and shows the answer. The PHP tests of the listing verify which items the filter, the search and the sort
     * order list.
     * @behavior
     */
    it("shows the filtered view again with the browser's back button @spec:ES-OVERVIEW-026", async () => {
        const view = await mountWithFilters([summerSale, blackWeek, productDetail]);

        await view.selectView('landing_page');
        await view.search('sale');
        await view.filter('statuses-published');
        await view.sortBy('name');
        await view.selectItem('summer-sale');

        expect(view.listedNames()).toEqual(['Summer sale']);

        await view.selectView('product');

        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ view: 'product', term: '', statuses: [] }),
        );
        expect(view.listedNames()).toEqual(['Product Detail']);
        expect(view.wrapper.get<HTMLInputElement>('.search-stub').element.value).toBe('');
        expect(view.pills()).toEqual([]);

        await view.goBack();

        expect(view.route.query).toMatchObject({
            view: 'landing_page',
            search: 'sale',
            statuses: 'published',
            sort: 'name',
        });
        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ view: 'landing_page', term: 'sale', statuses: ['published'], sort: 'name' }),
        );
        expect(view.listedNames()).toEqual(['Summer sale']);
        expect(view.pills()).toEqual(['statuses-published']);
        expect(view.details().text()).toContain('Summer sale');
    });

    /**
     * The Admin half of the example: the back button restores the filter and the sort order of the route, and the
     * page asks for this list again. The PHP tests of the listing verify which items the filter lists, and that the
     * latest edit comes first.
     * @behavior
     */
    it('first reverses the last filter or sort order with the back button @spec:ES-OVERVIEW-039', async () => {
        const view = await mountWithFilters([
            summerSale,
            inspiration,
            blackWeek,
            productDetail,
        ]);

        await view.selectView('landing_page');
        await view.filter('statuses-published');
        await view.sortBy('name');

        expect(view.listedNames()).toEqual(['Inspiration', 'Summer sale']);

        await view.goBack();

        expect(view.pills()).toEqual(['statuses-published']);
        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ statuses: ['published'], sort: 'lastEdit', direction: 'desc' }),
        );
        expect(view.listedNames()).toEqual(['Summer sale', 'Inspiration']);

        await view.goBack();

        expect(view.route.query).toEqual({ view: 'landing_page' });
        expect(view.pills()).toEqual([]);

        await view.search('sale');
        await view.selectItem('summer-sale');
        await view.goBack();

        expect(view.route.query).toEqual({});
        expect(view.listedNames()).toHaveLength(4);
    });

    /**
     * The Admin half of the example: after a reload, the page asks for the list of the route and shows its state.
     * The PHP tests of the listing verify which items the filter and the search list, and the sort by name.
     * @behavior
     */
    it('keeps the view, the search, the filters and the sort order after a reload @spec:ES-OVERVIEW-040', async () => {
        const view = await mountWithFilters(
            [
                summerSale,
                overviewItem({ name: 'Autumn sale' }),
                blackWeek,
                productDetail,
            ],
            {
                view: 'landing_page',
                search: 'sale',
                statuses: 'published',
                sort: 'name',
                direction: 'asc',
            },
        );

        expect(
            view.wrapper.get('.sw-experience-studio-overview-nav__views [aria-current="page"]').attributes('data-nav-item'),
        ).toBe('landing_page');
        expect(view.wrapper.get<HTMLInputElement>('.search-stub').element.value).toBe('sale');
        expect(view.pills()).toEqual(['statuses-published']);
        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({
                view: 'landing_page',
                term: 'sale',
                statuses: ['published'],
                sort: 'name',
                direction: 'asc',
            }),
        );
        expect(view.listedNames()).toEqual(['Autumn sale', 'Summer sale']);
    });

    /** @behavior */
    it('shows every column it offers until the merchant selects different ones', async () => {
        const view = await mountWithFilters([summerSale]);

        // No label and no workspace exists, so the table offers no column for them.
        expect(view.columns()).toEqual([
            'status',
            'lastEdit',
            'usage',
            'kind',
            'created',
        ]);
    });

    /** @behavior */
    it('lets the merchant select the columns of the table but not remove the name @spec:ES-OVERVIEW-017', async () => {
        // The table does not show the time of creation: the merchant removed the column before.
        const view = await mountWithFilters([summerSale], { columns: 'status,lastEdit,usage,kind' });

        expect(view.columns()).toEqual([
            'status',
            'lastEdit',
            'usage',
            'kind',
        ]);
        expect(view.wrapper.find('tbody td[data-column="created"]').exists()).toBe(false);

        await view.toggleColumn('created');

        expect(view.columns()).toEqual([
            'status',
            'lastEdit',
            'usage',
            'kind',
            'created',
        ]);
        expect(view.wrapper.get('tbody td[data-column="created"] time').attributes('datetime')).toBe(summerSale.createdAt);
        expect(view.wrapper.find('[data-column-option="name"]').exists()).toBe(false);

        await view.toggleColumn('usage');
        await view.toggleColumn('status');

        expect(view.columns()).toEqual(['lastEdit', 'kind', 'created']);
        expect(view.wrapper.find('.sw-experience-studio-overview-table__column-sort[data-column="name"]').exists()).toBe(
            true,
        );

        await view.reset();

        expect(view.columns()).toEqual([
            'status',
            'lastEdit',
            'usage',
            'kind',
            'created',
        ]);
    });
});
