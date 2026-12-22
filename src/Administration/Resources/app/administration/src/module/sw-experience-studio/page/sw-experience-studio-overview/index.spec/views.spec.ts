import { getExperienceStudioShellStore } from '../../../store/experience-studio-shell.store';
import type { ContentSystemLayoutOverviewSavedView } from 'src/core/service/api/content-system-layout-overview-view.api.service';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import {
    DISPLAY_MODE_KEY,
    mountOverview,
    OVERVIEW_ITEMS,
    overviewItem,
    translateWithValues,
} from './overview-page.fixtures';

/**
 * The behaviour is agreed in specs/content/experience-studio/layout-overview.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/page/sw-experience-studio-overview views', () => {
    let view: Awaited<ReturnType<typeof mountOverview>>;

    const { summerSale, inspiration, saleCategory, productDetail, productDetailWide, productDetailOld } = OVERVIEW_ITEMS;
    const SPRING_ID = 'a'.repeat(32);

    afterEach(() => {
        view?.wrapper.unmount();
        jest.restoreAllMocks();
        getExperienceStudioShellStore().$reset();
    });

    /** @behavior */
    it('opens with all items and shows the number of items of each view', async () => {
        view = await mountOverview({ items: [productDetail, saleCategory, summerSale] });

        expect(view.listedNames()).toHaveLength(3);
        expect(view.views()).toEqual([
            'all',
            'product',
            'category',
            'landing_page',
        ]);
        expect(
            view.wrapper
                .get(
                    '.sw-experience-studio-overview-nav__views [data-nav-item="all"] .sw-experience-studio-overview-nav-group__count',
                )
                .text(),
        ).toBe('3');
        expect(
            view.wrapper
                .get(
                    '.sw-experience-studio-overview-nav__views [data-nav-item="product"] .sw-experience-studio-overview-nav-group__count',
                )
                .text(),
        ).toBe('1');
        expect(view.wrapper.get('.sw-experience-studio-overview-header__heading').text()).toContain('(3)');
        expect(view.wrapper.findAll('.sw-experience-studio-overview-table__kind').map((kind) => kind.text())).toEqual([
            'sw-experience-studio.overview.kind.product',
            'sw-experience-studio.overview.kind.category',
            'sw-experience-studio.overview.kind.landingPage',
        ]);
    });

    /**
     * The Admin half of the example: the page clears the search and the selection, asks for the pages and shows
     * them. The PHP tests of the listing verify which items a view lists.
     * @behavior
     */
    it('clears the search and the selection for a different view @spec:ES-OVERVIEW-003', async () => {
        view = await mountOverview({ items: [summerSale, inspiration, productDetail] });

        await view.search('sale');
        await view.selectItem('summer-sale');
        expect(view.details().exists()).toBe(true);

        await view.selectView('landing_page');

        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ view: 'landing_page', term: '' }),
        );
        expect(view.listedNames()).toEqual(['Summer sale', 'Inspiration']);
        expect((view.wrapper.get('.search-stub').element as HTMLInputElement).value).toBe('');
        expect(view.details().exists()).toBe(false);
    });

    /** @behavior */
    it('shows the previous view with its search, sort order and selection after the back button', async () => {
        view = await mountOverview({
            items: [summerSale, inspiration, productDetail],
            userConfig: { [DISPLAY_MODE_KEY]: ['grid'] },
        });

        await view.selectView('landing_page');
        await view.search('sale');
        await view.wrapper.get('.sort-stub').setValue('name');
        await flushPromises();
        await view.selectItem('summer-sale');
        await view.selectView('product');

        expect(view.listedNames()).toEqual(['Product Detail']);

        await view.goBack();

        expect(
            view.wrapper
                .get('.sw-experience-studio-overview-nav__views [data-nav-item="landing_page"]')
                .attributes('aria-current'),
        ).toBe('page');
        expect((view.wrapper.get('.search-stub').element as HTMLInputElement).value).toBe('sale');
        expect(view.route.query.sort).toBe('name');
        expect(view.listedNames()).toEqual(['Summer sale']);
        expect(view.details().text()).toContain('Summer sale');
    });

    /**
     * The Admin half of the example: the back button asks for the pages again, and the page selects no item that the
     * answer does not have. The PHP tests of the listing verify that the server lists no deleted item.
     * @behavior
     */
    it('shows no selection after the back button when the item is gone @spec:ES-OVERVIEW-038', async () => {
        const oldCampaign = overviewItem({ name: 'Old campaign' });
        const items = [oldCampaign, summerSale, productDetail];

        view = await mountOverview({ items });
        await view.selectView('landing_page');
        await view.selectItem('old-campaign');
        await view.selectView('product');

        // A different user deletes the page.
        view.server.items = [summerSale, productDetail];
        await view.goBack();

        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(expect.objectContaining({ view: 'landing_page' }));
        expect(
            view.wrapper
                .get('.sw-experience-studio-overview-nav__views [data-nav-item="landing_page"]')
                .attributes('aria-current'),
        ).toBe('page');
        expect(view.listedNames()).toEqual(['Summer sale']);
        expect(view.wrapper.find('[data-item-id][aria-pressed="true"]').exists()).toBe(false);
        expect(view.details().exists()).toBe(false);
    });

    /** @behavior */
    it('adds a history step for a view and a sort order, but not for the search and the selection', async () => {
        view = await mountOverview({ items: [summerSale, inspiration], userConfig: { [DISPLAY_MODE_KEY]: ['grid'] } });

        await view.selectView('landing_page');
        await view.wrapper.get('.sort-stub').setValue('name');
        await flushPromises();
        expect(view.router.push).toHaveBeenCalledTimes(2);

        await view.search('sale');
        await view.selectItem('summer-sale');
        expect(view.router.push).toHaveBeenCalledTimes(2);

        await view.goBack();
        expect(view.route.query).toEqual({ view: 'landing_page' });

        await view.goBack();
        expect(view.route.query).toEqual({});
    });

    /**
     * After a reload, the page asks for the list of the route and shows its state. The PHP tests of the listing verify
     * which items the search finds and the sort by name.
     * @behavior
     */
    it('keeps the view, the search and the sort order of the route after a reload', async () => {
        view = await mountOverview({
            items: [
                summerSale,
                overviewItem({ name: 'Black Week Sale' }),
                inspiration,
                productDetail,
            ],
            query: { view: 'landing_page', search: 'sale', sort: 'name', direction: 'asc' },
        });

        expect(
            view.wrapper
                .get('.sw-experience-studio-overview-nav__views [data-nav-item="landing_page"]')
                .attributes('aria-current'),
        ).toBe('page');
        expect((view.wrapper.get('.search-stub').element as HTMLInputElement).value).toBe('sale');
        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ view: 'landing_page', term: 'sale', sort: 'name', direction: 'asc' }),
        );
        expect(view.listedNames()).toEqual(['Black Week Sale', 'Summer sale']);
    });

    /**
     * The Admin half of the example: the page shows the status and the usage that the server answers, without a
     * warning, and asks for the unused items. The PHP tests of the listing verify the status and which items are
     * unused.
     * @behavior
     */
    it('shows the status and an unused template without a warning @spec:ES-OVERVIEW-004', async () => {
        view = await mountOverview({
            items: [productDetail, productDetailWide, productDetailOld],
            userConfig: { [DISPLAY_MODE_KEY]: ['grid'] },
        });

        await view.selectView('product');

        expect(view.wrapper.findAll('.sw-experience-studio-overview-item-status').map((status) => status.text())).toEqual([
            'sw-experience-studio.overview.status.published',
            'sw-experience-studio.overview.status.published',
            'sw-experience-studio.overview.status.published',
        ]);

        const oldUsage = view.itemButton('product-detail-old').get('.sw-experience-studio-overview-card__fact');
        expect(oldUsage.text()).toBe('sw-experience-studio.overview.usage.notUsed');
        expect(view.wrapper.find('[role="alert"]').exists()).toBe(false);
        expect(view.wrapper.find('.mt-banner').exists()).toBe(false);

        await view.selectView('unused');
        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(expect.objectContaining({ view: 'unused' }));
        expect(view.listedNames()).toEqual(['Product Detail Old']);
    });

    /**
     * The Admin half of the example: the page sends the search with the view, offers to search all items when
     * nothing is found, and shows the answer. The PHP tests of the listing verify which items the search finds.
     * @behavior
     */
    it('searches the current view and offers to search all items @spec:ES-OVERVIEW-007', async () => {
        view = await mountOverview({ items: [summerSale, inspiration, saleCategory] });

        await view.selectView('landing_page');
        await view.search('sale');
        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ view: 'landing_page', term: 'sale' }),
        );
        expect(view.listedNames()).toEqual(['Summer sale']);

        await view.search('category');
        expect(view.listedNames()).toEqual([]);

        await view.wrapper.get('.sw-experience-studio-overview__search-all').trigger('click');
        await flushPromises();

        expect(
            view.wrapper.get('.sw-experience-studio-overview-nav__views [data-nav-item="all"]').attributes('aria-current'),
        ).toBe('page');
        expect((view.wrapper.get('.search-stub').element as HTMLInputElement).value).toBe('category');
        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ view: 'all', term: 'category' }),
        );
        expect(view.listedNames()).toEqual(['Sale category']);
    });

    /** @characterization */
    it('names the workspace in which the search finds nothing, and tells that an empty workspace has no items yet', async () => {
        const spring = {
            id: SPRING_ID,
            name: 'Spring collection',
            itemCount: 0,
            createdAt: '2026-11-01T09:00:00.000+00:00',
            createdBy: null,
        };
        view = await mountOverview({
            items: [summerSale],
            workspaces: [spring],
            query: { workspace: SPRING_ID },
            translate: translateWithValues,
        });

        expect(view.wrapper.get('.sw-experience-studio-overview__empty').text()).toContain(
            'sw-experience-studio.overview.empty.workspace.headline',
        );

        await view.search('sale');

        expect(view.wrapper.get('.sw-experience-studio-overview__nothing-found').text()).toContain(
            'sw-experience-studio.overview.nothingFound.description {"view":"Spring collection","search":"sale"}',
        );
        expect(view.wrapper.find('.sw-experience-studio-overview__search-all').exists()).toBe(true);
    });

    /**
     * The Overview works without the saved views, the labels and the stored choice between grid and table.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it.each([
        'savedViews',
        'labels',
        'userConfig',
    ] as const)('shows the list without what the failed request for the %s loads', async (request) => {
        const offlinePages: ContentSystemLayoutOverviewSavedView = {
            id: 'b'.repeat(32),
            name: 'Offline pages',
            shared: false,
            isOwner: true,
            state: {
                baseView: 'all',
                filter: { kinds: [], statuses: [], recent: false, unused: true },
                sort: null,
                columns: null,
            },
            createdAt: '2026-12-01T10:00:00.000+00:00',
            updatedAt: null,
        };
        const legal: ContentSystemLayoutLabel = { id: 'c'.repeat(32), name: 'Legal', color: 'teal', itemCount: 0 };

        view = await mountOverview({
            items: [summerSale, productDetail],
            userConfig: { [DISPLAY_MODE_KEY]: ['grid'] },
            savedViews: [offlinePages],
            labels: [legal],
            failingRequests: [request],
        });
        const names = (selector: string) => view.wrapper.findAll(selector).map((entry) => entry.text());

        expect(view.wrapper.find('.sw-experience-studio-overview__error').exists()).toBe(false);
        expect(view.listedNames()).toEqual(['Product Detail', 'Summer sale']);
        expect(names('.saved-view-stub')).toEqual(request === 'savedViews' ? [] : ['Offline pages']);
        expect(names('.label-stub')).toEqual(request === 'labels' ? [] : ['Legal']);
        // A user who did not choose yet sees the table, too.
        expect(view.wrapper.find('.sw-experience-studio-overview-table').exists()).toBe(request === 'userConfig');
    });

    /**
     * Unused is a view only while an item is unused. The route named Unused while the Overview showed All, so a
     * saved view stored Unused, and the list changed to Unused as soon as an item was unused again.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('names All in the route when the route names Unused and no item is unused', async () => {
        view = await mountOverview({ items: [summerSale, productDetail], query: { view: 'unused', search: 'Product' } });

        expect(view.route.query).toEqual({ search: 'Product' });
        expect(view.router.push).not.toHaveBeenCalled();
        expect(
            view.wrapper.get('.sw-experience-studio-overview-nav__views [data-nav-item="all"]').attributes('aria-current'),
        ).toBe('page');
        expect(view.listedNames()).toEqual(['Product Detail']);

        // A different user removes the assignments of a template, and the merchant searches again.
        view.server.items = [summerSale, productDetail, productDetailOld];
        await view.search('Product Detail');

        expect(view.views()).toContain('unused');
        expect(
            view.wrapper.get('.sw-experience-studio-overview-nav__views [data-nav-item="all"]').attributes('aria-current'),
        ).toBe('page');
        expect(view.listedNames()).toEqual(['Product Detail', 'Product Detail Old']);
    });

    /**
     * A saved view keeps its view. Based on Unused, it lists nothing while no item is unused, so a merchant who cleans
     * up does not take the other items for unused ones.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('lists nothing in a saved view based on Unused while no item is unused', async () => {
        const unusedByName: ContentSystemLayoutOverviewSavedView = {
            id: 'c'.repeat(32),
            name: 'Unused by name',
            shared: false,
            isOwner: true,
            state: {
                baseView: 'unused',
                filter: { kinds: [], statuses: [], recent: false, unused: false },
                sort: { field: 'name', direction: 'asc' },
                columns: null,
            },
            createdAt: '2026-12-01T10:00:00.000+00:00',
            updatedAt: null,
        };
        const query = { savedView: unusedByName.id, view: 'unused', sort: 'name', direction: 'asc' };

        view = await mountOverview({ items: [summerSale, productDetail], savedViews: [unusedByName], query });

        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(expect.objectContaining({ view: 'unused' }));
        expect(view.listedNames()).toEqual([]);
        expect(view.route.query).toEqual(query);
        expect(view.wrapper.get('.sw-experience-studio-overview-header__heading').text()).toContain('Unused by name');
    });

    /** @characterization */
    it('offers to load the items again when the request fails', async () => {
        view = await mountOverview({ items: [summerSale], query: { view: 'landing_page' } });
        expect(view.wrapper.find('.sw-experience-studio-overview__error').exists()).toBe(false);

        view.overviewService.getOverview.mockRejectedValueOnce(new Error('failed'));
        await view.selectView('all');

        expect(view.wrapper.find('.sw-experience-studio-overview__error').exists()).toBe(true);
        expect(view.listedNames()).toEqual([]);
    });
});
