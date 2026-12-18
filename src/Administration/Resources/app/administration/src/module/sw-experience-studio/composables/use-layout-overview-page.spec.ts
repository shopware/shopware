/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import { defineComponent, h } from 'vue';
import type {
    ContentSystemLayoutOverviewItem,
    ContentSystemLayoutOverviewPage,
    ContentSystemLayoutOverviewRequest,
} from 'src/core/service/api/content-system-layout-overview.api.service';
import useLayoutOverviewPage from './use-layout-overview-page';
import type { UseLayoutOverviewPageReturn } from './use-layout-overview-page';

function item(overrides: Partial<ContentSystemLayoutOverviewItem>): ContentSystemLayoutOverviewItem {
    return {
        id: (overrides.name ?? 'layout').toLowerCase().replace(/\s+/g, '-'),
        name: 'Layout',
        kind: 'landing_page',
        status: 'published',
        lastEditedAt: '2026-12-01T10:00:00.000+00:00',
        createdAt: '2026-11-01T09:00:00.000+00:00',
        usage: null,
        assignedCount: 0,
        keptLandingPageCount: 0,
        unused: false,
        default: false,
        defaultSalesChannels: [],
        workspaces: [],
        labelIds: [],
        ...overrides,
    };
}

function pageOf(
    items: ContentSystemLayoutOverviewItem[],
    overrides: Partial<ContentSystemLayoutOverviewPage> = {},
): ContentSystemLayoutOverviewPage {
    return {
        items,
        total: items.length,
        totalWithoutSearch: items.length,
        page: 1,
        selected: null,
        views: { all: items.length, product: 0, category: 0, landing_page: items.length, unused: 0 },
        defaults: {},
        workspaces: [],
        ...overrides,
    };
}

/** An answer of the server that the test gives when it wants to. */
function answerLater() {
    let resolve!: (page: ContentSystemLayoutOverviewPage) => void;
    let reject!: (error: Error) => void;
    const promise = new Promise<ContentSystemLayoutOverviewPage>((res, rej) => {
        resolve = res;
        reject = rej;
    });

    return { promise, resolve, reject };
}

const getOverview = jest.fn<Promise<ContentSystemLayoutOverviewPage>, [ContentSystemLayoutOverviewRequest]>();

/** The composable registers a hook of the component, so it runs inside a component that the test can unmount. */
function mountPage() {
    let page!: UseLayoutOverviewPageReturn;
    const wrapper = mount(
        defineComponent({
            setup() {
                page = useLayoutOverviewPage();

                return () => h('div');
            },
        }),
    );

    return { page, wrapper };
}

const HOME = item({ name: 'Home' });
const SALE = item({ name: 'Sale' });
const SPRING = item({ name: 'Spring' });

describe('module/sw-experience-studio/composables/use-layout-overview-page', () => {
    beforeEach(() => {
        jest.spyOn(Shopware, 'Service').mockImplementation(((name: string) => {
            return { contentSystemLayoutOverviewService: { getOverview } }[name];
        }) as never);
    });

    afterEach(() => {
        getOverview.mockReset();
        jest.restoreAllMocks();
    });

    /** @characterization */
    it('shows the page that the server answers and asks for it with the given request', async () => {
        const answer = pageOf([HOME, SALE], {
            total: 12,
            totalWithoutSearch: 20,
            page: 2,
            selected: SPRING,
            defaults: { landing_page: HOME.id },
        });
        getOverview.mockResolvedValueOnce(answer);
        const { page } = mountPage();

        expect(page.isLoading.value).toBe(true);

        await page.load({ view: 'all', term: 'a' });

        expect(getOverview).toHaveBeenCalledWith({ view: 'all', term: 'a' });
        expect(page.items.value).toEqual([HOME, SALE]);
        expect(page.total.value).toBe(12);
        expect(page.totalWithoutSearch.value).toBe(20);
        expect(page.loadedPage.value).toBe(2);
        expect(page.selectedResult.value).toEqual(SPRING);
        expect(page.viewCounts.value).toEqual(answer.views);
        expect(page.defaults.value).toEqual({ landing_page: HOME.id });
        expect(page.isLoading.value).toBe(false);
        expect(page.hasLoadError.value).toBe(false);
    });

    /**
     * A slow answer of an earlier request must not replace the list of a later one, for example while the merchant types.
     * @characterization
     */
    it('counts only the answer of the last request, also when an earlier answer arrives later', async () => {
        const earlier = answerLater();
        const later = answerLater();
        getOverview.mockReturnValueOnce(earlier.promise).mockReturnValueOnce(later.promise);
        const onEarlierLoaded = jest.fn();
        const onLaterLoaded = jest.fn();
        const { page } = mountPage();

        const earlierLoad = page.load({ term: 'h' }, { onLoaded: onEarlierLoaded });
        const laterLoad = page.load({ term: 'ho' }, { onLoaded: onLaterLoaded });

        later.resolve(pageOf([HOME]));
        await laterLoad;
        earlier.resolve(pageOf([HOME, SALE, SPRING]));
        await earlierLoad;

        expect(page.items.value).toEqual([HOME]);
        expect(page.total.value).toBe(1);
        expect(onLaterLoaded).toHaveBeenCalledTimes(1);
        expect(onEarlierLoaded).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('keeps loading until the last request answers', async () => {
        const earlier = answerLater();
        const later = answerLater();
        getOverview.mockReturnValueOnce(earlier.promise).mockReturnValueOnce(later.promise);
        const { page } = mountPage();

        const earlierLoad = page.load({ term: 'h' });
        const laterLoad = page.load({ term: 'ho' });

        earlier.resolve(pageOf([HOME, SALE]));
        await earlierLoad;

        expect(page.isLoading.value).toBe(true);
        expect(page.items.value).toEqual([]);

        later.resolve(pageOf([HOME]));
        await laterLoad;

        expect(page.isLoading.value).toBe(false);
    });

    /** @characterization */
    it('ignores the failure of a request that a later request replaced', async () => {
        const earlier = answerLater();
        getOverview.mockReturnValueOnce(earlier.promise).mockResolvedValueOnce(pageOf([HOME]));
        const { page } = mountPage();

        const earlierLoad = page.load({ term: 'h' });
        await page.load({ term: 'ho' });
        earlier.reject(new Error('Network Error'));
        await earlierLoad;

        expect(page.items.value).toEqual([HOME]);
        expect(page.hasLoadError.value).toBe(false);
    });

    /**
     * The left panel keeps the numbers of the views and the workspaces, and the defaults stay marked.
     * @characterization
     */
    it('shows an empty page after a failed request, but keeps the view counts, the defaults and the workspaces', async () => {
        const workspace = {
            id: 'c'.repeat(32),
            name: 'Spring campaign',
            itemCount: 2,
            createdAt: '2026-11-01T09:00:00.000+00:00',
            createdBy: null,
        };
        const answer = pageOf([HOME, SALE], {
            total: 30,
            totalWithoutSearch: 30,
            page: 2,
            selected: HOME,
            defaults: { landing_page: HOME.id },
            workspaces: [workspace],
        });
        getOverview.mockResolvedValueOnce(answer).mockRejectedValueOnce(new Error('Network Error'));
        const { page } = mountPage();

        await page.load({ page: 2 });
        await page.load({ page: 3 });

        expect(page.items.value).toEqual([]);
        expect(page.total.value).toBe(0);
        expect(page.totalWithoutSearch.value).toBe(0);
        expect(page.loadedPage.value).toBe(1);
        expect(page.selectedResult.value).toBeNull();
        expect(page.viewCounts.value).toEqual(answer.views);
        expect(page.defaults.value).toEqual({ landing_page: HOME.id });
        expect(page.workspaces.value).toEqual([workspace]);
        expect(page.hasLoadError.value).toBe(true);
        expect(page.isLoading.value).toBe(false);
    });

    /** @characterization */
    it('forgets the failure as soon as the next request starts', async () => {
        const next = answerLater();
        getOverview.mockRejectedValueOnce(new Error('Network Error')).mockReturnValueOnce(next.promise);
        const { page } = mountPage();

        await page.load({});

        expect(page.hasLoadError.value).toBe(true);

        const nextLoad = page.load({});

        expect(page.hasLoadError.value).toBe(false);

        next.resolve(pageOf([HOME]));
        await nextLoad;

        expect(page.items.value).toEqual([HOME]);
    });

    /**
     * The page names the list that the server answered in the route before the loader hides.
     * @characterization
     */
    it('passes the page to onLoaded and keeps loading until onLoaded is done', async () => {
        const answer = pageOf([HOME]);
        const onLoadedDone = answerLater();
        const seen: { items: ContentSystemLayoutOverviewItem[]; isLoading: boolean }[] = [];
        getOverview.mockResolvedValueOnce(answer);
        const { page } = mountPage();

        const load = page.load(
            {},
            {
                onLoaded: async (loaded) => {
                    seen.push({ items: loaded.items, isLoading: page.isLoading.value });
                    await onLoadedDone.promise;
                },
            },
        );
        await flushPromises();

        expect(seen).toEqual([{ items: [HOME], isLoading: true }]);
        expect(page.items.value).toEqual([HOME]);
        expect(page.isLoading.value).toBe(true);

        onLoadedDone.resolve(answer);
        await load;

        expect(page.isLoading.value).toBe(false);
    });

    /**
     * A failed change of the route after the request is no failed request: the list that loaded stays, and the caller
     * gets the error.
     * @characterization
     */
    it('keeps the page and rejects the load when onLoaded fails', async () => {
        getOverview.mockResolvedValueOnce(pageOf([HOME]));
        const { page } = mountPage();
        const error = new Error('Navigation failed');

        await expect(
            page.load(
                {},
                {
                    onLoaded: () => {
                        throw error;
                    },
                },
            ),
        ).rejects.toBe(error);

        expect(page.items.value).toEqual([HOME]);
        expect(page.hasLoadError.value).toBe(false);
        expect(page.isLoading.value).toBe(false);
    });

    /**
     * Once a list is shown, a change like a new search loads the next page behind the current one, without a loader.
     * @characterization
     */
    it('shows the loader again only when the request asks for it', async () => {
        const quiet = answerLater();
        const withLoader = answerLater();
        getOverview
            .mockResolvedValueOnce(pageOf([HOME]))
            .mockReturnValueOnce(quiet.promise)
            .mockReturnValueOnce(withLoader.promise);
        const { page } = mountPage();

        await page.load({});

        const quietLoad = page.load({ term: 'h' });

        expect(page.isLoading.value).toBe(false);

        quiet.resolve(pageOf([HOME]));
        await quietLoad;

        const loaderLoad = page.load({ view: 'product' }, { showLoader: true });

        expect(page.isLoading.value).toBe(true);

        withLoader.resolve(pageOf([]));
        await loaderLoad;

        expect(page.isLoading.value).toBe(false);
    });

    /** @characterization */
    it('ignores an answer that arrives after the merchant left the Overview', async () => {
        const answer = answerLater();
        const onLoaded = jest.fn();
        getOverview.mockReturnValueOnce(answer.promise);
        const { page, wrapper } = mountPage();

        const load = page.load({}, { onLoaded });
        wrapper.unmount();
        answer.resolve(pageOf([HOME]));
        await load;

        expect(page.items.value).toEqual([]);
        expect(onLoaded).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('changes the items and the selected item with updateItems', async () => {
        const labelId = 'd'.repeat(32);
        getOverview.mockResolvedValueOnce(pageOf([HOME, SALE], { selected: SPRING }));
        const { page } = mountPage();
        await page.load({});

        page.updateItems((entry) => (entry.id === SALE.id ? entry : { ...entry, labelIds: [labelId] }));

        expect(page.items.value).toEqual([{ ...HOME, labelIds: [labelId] }, SALE]);
        expect(page.selectedResult.value).toEqual({ ...SPRING, labelIds: [labelId] });
    });

    /** @characterization */
    it('keeps no selected item with updateItems when none is selected', async () => {
        const update = jest.fn((entry: ContentSystemLayoutOverviewItem) => entry);
        getOverview.mockResolvedValueOnce(pageOf([HOME]));
        const { page } = mountPage();
        await page.load({});

        page.updateItems(update);

        expect(page.selectedResult.value).toBeNull();
        expect(update).toHaveBeenCalledTimes(1);
    });
});
