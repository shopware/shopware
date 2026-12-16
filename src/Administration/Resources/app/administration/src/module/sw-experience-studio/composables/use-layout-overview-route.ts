import { computed, onBeforeUnmount, watch } from 'vue';
import type { ComputedRef } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import type { LocationQuery, LocationQueryRaw } from 'vue-router';
import { getExperienceStudioShellStore } from '../store/experience-studio-shell.store';
import { cleanQuery } from '../util/layout-overview.util';
import { withPageOfChange } from '../util/layout-overview-pagination.util';

/** The name of the route of the Overview. */
const LAYOUT_OVERVIEW_ROUTE = 'sw.experience.studio.index';

/**
 * @private
 * @sw-package discovery
 */
export interface UseLayoutOverviewRouteReturn {
    /** The query of the route: the state of the Overview. */
    query: ComputedRef<LocationQuery>;
    /** Whether the merchant still sees the Overview: a request that ends later must not change the route then. */
    isShown: () => boolean;
    updateQuery: (changes: LocationQueryRaw, addHistoryStep: boolean) => Promise<unknown>;
    openList: (query: LocationQueryRaw) => Promise<unknown>;
    openLayout: (layoutId: string) => Promise<unknown>;
    openPreview: (layoutId: string) => void;
    openWorkspace: (workspaceId: string) => Promise<unknown>;
}

/**
 * The state of the Overview lives in the query of its route, so the back button and a reload show the same list
 * again: the view, the search, the filters, the sort order, the columns, the page and the selected item. This is how
 * the Overview reads and changes it, and how it leaves for the editor and the preview. The main toolbar keeps the query, so the way
 * back from the editor shows the same list.
 *
 * After the merchant left the Overview, for example while a request still ran, the route stays.
 *
 * @private
 * @sw-package discovery
 */
export default function useLayoutOverviewRoute(): UseLayoutOverviewRouteReturn {
    const route = useRoute();
    const router = useRouter();
    let isUnmounted = false;

    onBeforeUnmount(() => {
        isUnmounted = true;
    });

    // The route changes before the Overview is gone: the query of the editor is not the state of the Overview.
    const isOverviewRoute = () => route.name === LAYOUT_OVERVIEW_ROUTE;

    watch(
        () => route.query,
        (query) => {
            if (isOverviewRoute()) {
                getExperienceStudioShellStore().rememberOverviewQuery(query);
            }
        },
        { immediate: true },
    );

    const isShown = () => !isUnmounted && isOverviewRoute();

    return {
        query: computed(() => route.query),

        isShown,

        /**
         * A change that the merchant can go back from adds a step to the browser history, others replace the current
         * step. A different search, sort order or filter starts at the first page.
         */
        updateQuery(changes: LocationQueryRaw, addHistoryStep: boolean): Promise<unknown> {
            if (!isShown()) {
                return Promise.resolve();
            }

            const location = {
                name: LAYOUT_OVERVIEW_ROUTE,
                query: cleanQuery({ ...route.query, ...withPageOfChange(changes) }),
            };

            return addHistoryStep ? router.push(location) : router.replace(location);
        },

        /** A different list starts at its first page, and keeps the number of items on each page. */
        openList(query: LocationQueryRaw): Promise<unknown> {
            if (!isShown()) {
                return Promise.resolve();
            }

            return router.push({
                name: LAYOUT_OVERVIEW_ROUTE,
                query: cleanQuery({ ...query, limit: route.query.limit }),
            });
        },

        openLayout(layoutId: string): Promise<unknown> {
            return router.push({ name: 'sw.experience.studio.detail', params: { id: layoutId } });
        },

        /**
         * The preview opens in its own browser tab, which chooses the sales channel, the entity and the language, so
         * the Overview stays as it is.
         */
        openPreview(layoutId: string): void {
            const { href } = router.resolve({ name: 'sw.experience.studio.preview', params: { layoutId } });

            window.open(href, '_blank', 'noopener');
        },

        openWorkspace(workspaceId: string): Promise<unknown> {
            return router.push({ name: 'sw.experience.studio.workspace', params: { workspaceId } });
        },
    };
}
