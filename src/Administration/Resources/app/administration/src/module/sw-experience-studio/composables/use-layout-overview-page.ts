import { onBeforeUnmount, ref } from 'vue';
import type { Ref } from 'vue';
import type {
    ContentSystemLayoutOverviewItem,
    ContentSystemLayoutOverviewKind,
    ContentSystemLayoutOverviewPage,
    ContentSystemLayoutOverviewRequest,
    ContentSystemLayoutOverviewWorkspace,
} from 'src/core/service/api/content-system-layout-overview.api.service';
import type { LayoutOverviewView } from '../util/layout-overview.util';

type Item = ContentSystemLayoutOverviewItem;

/**
 * @private
 * @sw-package discovery
 */
export interface LoadLayoutOverviewPageOptions {
    /** Shows the loader instead of the list while the request runs. */
    showLoader?: boolean;
    /**
     * Gets the page when it is the answer of the last request, before the loader hides, for example to name the page
     * that the server listed in the route. An error of it rejects the load, but keeps the page.
     */
    onLoaded?: (page: ContentSystemLayoutOverviewPage) => Promise<void> | void;
}

/**
 * @private
 * @sw-package discovery
 */
export interface UseLayoutOverviewPageReturn {
    /** The items of the page. */
    items: Ref<Item[]>;
    /** The number of items of the list, and of the list without the search. */
    total: Ref<number>;
    totalWithoutSearch: Ref<number>;
    /** The page that the server listed last, which can be a different page than the request asked for. */
    loadedPage: Ref<number>;
    /** The selected item, also when it is on a different page. */
    selectedResult: Ref<Item | null>;
    /** The number of items of each view. */
    viewCounts: Ref<Record<LayoutOverviewView, number>>;
    /** The default layout of each template kind for all sales channels. */
    defaults: Ref<Partial<Record<ContentSystemLayoutOverviewKind, string | null>>>;
    workspaces: Ref<ContentSystemLayoutOverviewWorkspace[]>;
    isLoading: Ref<boolean>;
    hasLoadError: Ref<boolean>;
    load: (request: ContentSystemLayoutOverviewRequest, options?: LoadLayoutOverviewPageOptions) => Promise<void>;
    /** Changes the items of the page and the selected item, for example after a change of their labels. */
    updateItems: (update: (item: Item) => Item) => void;
}

type Page = ContentSystemLayoutOverviewPage;

/**
 * The page the Overview shows when its request failed: no items, but the numbers of the views, the defaults and the
 * workspaces it knows already.
 */
function createFailedPage(known: Pick<Page, 'views' | 'defaults' | 'workspaces'>): Page {
    return { items: [], total: 0, totalWithoutSearch: 0, page: 1, selected: null, ...known };
}

/** The answer of the server, or null when the request failed. */
async function fetchPage(request: ContentSystemLayoutOverviewRequest): Promise<Page | null> {
    try {
        return await Shopware.Service('contentSystemLayoutOverviewService').getOverview(request);
    } catch {
        return null;
    }
}

/**
 * One page of the Overview as the server lists it, with the number of items of each view, the defaults and the
 * workspaces. Only the answer of the last request counts: an answer that a later request replaced is ignored, and so
 * is one that arrives after the merchant left the Overview. When the request fails, the list is empty and keeps the
 * numbers of the views, the defaults and the workspaces of the last page.
 *
 * @private
 * @sw-package discovery
 */
export default function useLayoutOverviewPage(): UseLayoutOverviewPageReturn {
    const items = ref<Item[]>([]);
    const total = ref(0);
    const totalWithoutSearch = ref(0);
    const loadedPage = ref(1);
    const selectedResult = ref<Item | null>(null);
    const viewCounts = ref<Record<LayoutOverviewView, number>>({
        all: 0,
        product: 0,
        category: 0,
        landing_page: 0,
        unused: 0,
    });
    const defaults = ref<Partial<Record<ContentSystemLayoutOverviewKind, string | null>>>({});
    const workspaces = ref<ContentSystemLayoutOverviewWorkspace[]>([]);
    const isLoading = ref(true);
    const hasLoadError = ref(false);
    let lastRequestId = 0;

    onBeforeUnmount(() => {
        lastRequestId += 1;
    });

    function show(page: Page): void {
        items.value = page.items;
        total.value = page.total;
        totalWithoutSearch.value = page.totalWithoutSearch;
        loadedPage.value = page.page;
        selectedResult.value = page.selected;
        viewCounts.value = page.views;
        defaults.value = page.defaults;
        workspaces.value = page.workspaces;
    }

    async function load(
        request: ContentSystemLayoutOverviewRequest,
        { showLoader = false, onLoaded }: LoadLayoutOverviewPageOptions = {},
    ): Promise<void> {
        lastRequestId += 1;
        const requestId = lastRequestId;
        const isCurrent = () => requestId === lastRequestId;

        isLoading.value = isLoading.value || showLoader;
        hasLoadError.value = false;

        const page = await fetchPage(request);

        try {
            if (!isCurrent()) {
                return;
            }

            if (page === null) {
                show(createFailedPage({ views: viewCounts.value, defaults: defaults.value, workspaces: workspaces.value }));
                hasLoadError.value = true;

                return;
            }

            show(page);
            // Outside of the request: an error of the callback is no failed request, so the list stays.
            await onLoaded?.(page);
        } finally {
            if (isCurrent()) {
                isLoading.value = false;
            }
        }
    }

    function updateItems(update: (item: Item) => Item): void {
        items.value = items.value.map(update);
        selectedResult.value = selectedResult.value === null ? null : update(selectedResult.value);
    }

    return {
        items,
        total,
        totalWithoutSearch,
        loadedPage,
        selectedResult,
        viewCounts,
        defaults,
        workspaces,
        isLoading,
        hasLoadError,
        load,
        updateItems,
    };
}
