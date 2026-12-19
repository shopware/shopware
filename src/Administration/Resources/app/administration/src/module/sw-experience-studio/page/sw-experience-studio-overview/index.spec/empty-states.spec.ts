import type { ContentSystemLayoutOverviewSavedView } from 'src/core/service/api/content-system-layout-overview-view.api.service';
import { mountOverview, OVERVIEW_ITEMS } from './overview-page.fixtures';

const { summerSale, inspiration, productDetail } = OVERVIEW_ITEMS;

/** A saved view that lists the unused pages: none of the items of these specs. */
const unusedPages: ContentSystemLayoutOverviewSavedView = {
    id: 'unused-pages',
    name: 'Unused pages',
    shared: false,
    isOwner: true,
    state: {
        baseView: 'all',
        filter: { kinds: ['landing_page'], statuses: [], recent: false, unused: true },
        sort: { field: 'name', direction: 'asc' },
        columns: ['status'],
    },
    createdAt: '2026-12-01T10:00:00.000+00:00',
    updatedAt: null,
};

/** The route of the saved view as it stores it, and with the changes of `query`. */
function savedViewQuery(query: Record<string, string> = {}) {
    return {
        savedView: 'unused-pages',
        kinds: 'landing_page',
        unused: '1',
        sort: 'name',
        direction: 'asc',
        columns: 'status',
        ...query,
    };
}

async function mountEmptyList(query: Record<string, string>) {
    const view = await mountOverview({
        items: [summerSale, inspiration, productDetail],
        savedViews: [unusedPages],
        query,
    });
    const find = (element: string) => view.wrapper.find(`.sw-experience-studio-overview__${element}`);

    return { ...view, find };
}

/**
 * What an empty list offers: a search that finds nothing offers to search all items, and Reset shows only when it
 * changes the list.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/page/sw-experience-studio-overview empty states', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /**
     * When the search finds nothing, the Overview offers to search all items, also in a list with filters.
     * @behavior
     */
    it('offers to search all items when a search in a saved view with filters finds nothing', async () => {
        const view = await mountEmptyList(savedViewQuery({ search: 'sale' }));

        expect(view.find('nothing-found').exists()).toBe(true);
        expect(view.find('no-match').exists()).toBe(false);
        expect(view.find('reset').exists()).toBe(false);

        await view.click('.sw-experience-studio-overview__search-all');

        expect(view.route.query).toEqual({ search: 'sale' });
        expect(view.listedNames()).toEqual(['Summer sale']);
    });

    /**
     * Reset restores what the saved view stores, which an unchanged saved view shows already.
     * @behavior
     */
    it('offers no reset in an unchanged saved view that lists nothing', async () => {
        const view = await mountEmptyList(savedViewQuery());

        expect(view.find('no-match').text()).toContain('sw-experience-studio.overview.filter.empty.descriptionSavedView');
        expect(view.find('reset').exists()).toBe(false);
    });

    /**
     * A reset of the sort order or the columns lists the same items, so it does not help an empty list.
     * @behavior
     */
    it.each([
        ['sort order', { sort: 'usage', direction: 'desc' }],
        ['columns', { columns: 'status,lastEdit' }],
    ])('offers no reset in a saved view that lists nothing and has only a different %s', async (_, change) => {
        const view = await mountEmptyList(savedViewQuery(change));

        expect(view.find('no-match').text()).toContain('sw-experience-studio.overview.filter.empty.descriptionSavedView');
        expect(view.find('reset').exists()).toBe(false);
    });

    /** @behavior */
    it('offers to reset a changed saved view that lists nothing to what it stores', async () => {
        const view = await mountEmptyList(savedViewQuery({ recent: '1' }));

        expect(view.find('no-match').text()).toContain('sw-experience-studio.overview.filter.empty.description');

        await view.click('.sw-experience-studio-overview__reset');

        expect(view.route.query).toEqual(savedViewQuery());
    });

    /**
     * The list of All offers no search of all items, so Reset is the way to more items there.
     * @behavior
     */
    it('offers to reset the filters when a search in All with filters finds nothing, and keeps the search', async () => {
        const view = await mountEmptyList({ kinds: 'product', search: 'sale' });

        expect(view.find('nothing-found').exists()).toBe(true);
        expect(view.find('search-all').exists()).toBe(false);

        await view.click('.sw-experience-studio-overview__reset');

        expect(view.route.query).toEqual({ search: 'sale' });
        expect(view.listedNames()).toEqual(['Summer sale']);
    });
});
