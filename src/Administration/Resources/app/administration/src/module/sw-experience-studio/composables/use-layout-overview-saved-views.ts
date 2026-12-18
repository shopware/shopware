import { ref } from 'vue';
import type { Ref } from 'vue';
import type { ContentSystemLayoutOverviewSavedView } from 'src/core/service/api/content-system-layout-overview-view.api.service';

/**
 * @private
 * @sw-package discovery
 */
export interface UseLayoutOverviewSavedViewsReturn {
    savedViews: Ref<ContentSystemLayoutOverviewSavedView[]>;
    loadSavedViews: () => Promise<void>;
}

/**
 * The saved views of the Overview: the own ones of the user and the shared ones. The Overview works without them, so a
 * failure only leaves them out.
 *
 * @private
 * @sw-package discovery
 */
export default function useLayoutOverviewSavedViews(): UseLayoutOverviewSavedViewsReturn {
    const savedViews = ref<ContentSystemLayoutOverviewSavedView[]>([]);

    return {
        savedViews,

        async loadSavedViews(): Promise<void> {
            try {
                savedViews.value = await Shopware.Service('contentSystemLayoutOverviewViewService').getViews();
            } catch {
                savedViews.value = [];
            }
        },
    };
}
