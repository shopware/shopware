import { ref } from 'vue';
import type { Ref } from 'vue';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';

/**
 * @private
 * @sw-package discovery
 */
export interface UseLayoutOverviewLabelsReturn {
    labels: Ref<ContentSystemLayoutLabel[]>;
    /** Whether the labels are loaded, so the Overview can tell which label of a filter a user deleted. */
    hasLoadedLabels: Ref<boolean>;
    loadLabels: () => Promise<void>;
}

/**
 * The labels of the Overview. The Overview works without them, so a failure only leaves them out. Without the labels,
 * the Overview cannot tell which label of a filter a user deleted, so the filter keeps all of them.
 *
 * @private
 * @sw-package discovery
 */
export default function useLayoutOverviewLabels(): UseLayoutOverviewLabelsReturn {
    const labels = ref<ContentSystemLayoutLabel[]>([]);
    const hasLoadedLabels = ref(false);

    return {
        labels,
        hasLoadedLabels,

        async loadLabels(): Promise<void> {
            try {
                labels.value = await Shopware.Service('contentSystemLayoutLabelService').getLabels();
                hasLoadedLabels.value = true;
            } catch {
                labels.value = [];
                hasLoadedLabels.value = false;
            }
        },
    };
}
