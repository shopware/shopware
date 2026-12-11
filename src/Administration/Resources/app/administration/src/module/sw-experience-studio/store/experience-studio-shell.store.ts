import type { LocationQuery } from 'vue-router';

type ExperienceStudioShellState = {
    overviewQuery: LocationQuery;
};

/**
 * Keeps what the main toolbar needs across the Overview and the editor: the state of the Overview when the user
 * left it, so the way back shows the same view, search, sort order and selection.
 *
 * @private
 * @sw-package discovery
 */
const experienceStudioShellStore = Shopware.Store.register({
    id: 'experienceStudioShell',

    state: (): ExperienceStudioShellState => ({
        overviewQuery: {},
    }),

    actions: {
        rememberOverviewQuery(query: LocationQuery): void {
            this.overviewQuery = { ...query };
        },
    },
});

/**
 * @private
 * @sw-package discovery
 */
export type ExperienceStudioShellStore = ReturnType<typeof experienceStudioShellStore>;

/**
 * @private
 * @sw-package discovery
 */
export default experienceStudioShellStore;

/**
 * @private
 * @sw-package discovery
 */
export function getExperienceStudioShellStore(): ExperienceStudioShellStore {
    return Shopware.Store.get('experienceStudioShell' as never) as ExperienceStudioShellStore;
}
