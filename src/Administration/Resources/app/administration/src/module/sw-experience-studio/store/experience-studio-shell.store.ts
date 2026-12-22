import type { LocationQuery } from 'vue-router';

type ExperienceStudioShellState = {
    overviewQuery: LocationQuery;
    singleEditorLayoutId: string | null;
};

/**
 * Keeps what the main toolbar needs across the Overview and the editors: the state of the Overview when the user
 * left it, so the way back shows the same view, search, sort order and selection, and the item that the user last
 * had open in the single editor, so the way back opens it again.
 *
 * @private
 * @sw-package discovery
 */
const experienceStudioShellStore = Shopware.Store.register({
    id: 'experienceStudioShell',

    state: (): ExperienceStudioShellState => ({
        overviewQuery: {},
        singleEditorLayoutId: null,
    }),

    actions: {
        rememberOverviewQuery(query: LocationQuery): void {
            this.overviewQuery = { ...query };
        },

        rememberSingleEditorLayout(layoutId: string): void {
            this.singleEditorLayoutId = layoutId;
        },

        /** Forgets the item only when it is the remembered one, so a link to a deleted item keeps the last item. */
        forgetSingleEditorLayout(layoutId: string): void {
            if (this.singleEditorLayoutId === layoutId) {
                this.singleEditorLayoutId = null;
            }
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
    return Shopware.Store.get('experienceStudioShell');
}
