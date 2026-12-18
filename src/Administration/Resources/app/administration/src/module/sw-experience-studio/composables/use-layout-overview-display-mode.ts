import { ref } from 'vue';
import type { Ref } from 'vue';

/**
 * Whether the Overview shows its list as a grid or as a table.
 *
 * @private
 * @sw-package discovery
 */
export type LayoutOverviewDisplayMode = 'grid' | 'table';

const DISPLAY_MODE_CONFIG_KEY = 'experience-studio.overview.displayMode';

/**
 * @private
 * @sw-package discovery
 */
export interface UseLayoutOverviewDisplayModeReturn {
    displayMode: Ref<LayoutOverviewDisplayMode>;
    loadDisplayMode: () => Promise<void>;
    setDisplayMode: (displayMode: LayoutOverviewDisplayMode) => Promise<void>;
}

/**
 * The choice between grid and table, which the Overview keeps for each user. A user who did not choose yet sees the
 * table. The Overview works without the stored choice, so a failure to load it keeps the table, and a failure to store
 * it keeps the choice for this visit.
 *
 * @private
 * @sw-package discovery
 */
export default function useLayoutOverviewDisplayMode(): UseLayoutOverviewDisplayModeReturn {
    const displayMode = ref<LayoutOverviewDisplayMode>('table');

    return {
        displayMode,

        async loadDisplayMode(): Promise<void> {
            try {
                const response = await Shopware.Service('userConfigService').search([DISPLAY_MODE_CONFIG_KEY]);
                const stored = (response?.data?.[DISPLAY_MODE_CONFIG_KEY] as string[] | undefined)?.[0];

                if (stored === 'grid' || stored === 'table') {
                    displayMode.value = stored;
                }
            } catch {
                // The Overview shows the table, as to a user who did not choose yet.
            }
        },

        async setDisplayMode(value: LayoutOverviewDisplayMode): Promise<void> {
            if (displayMode.value === value) {
                return;
            }

            displayMode.value = value;

            try {
                await Shopware.Service('userConfigService').upsert({ [DISPLAY_MODE_CONFIG_KEY]: [value] });
            } catch {
                // The choice still applies to this visit; it is only not stored for the next one.
            }
        },
    };
}
