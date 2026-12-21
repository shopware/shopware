import type { ContentSystemMappingCandidate } from 'src/core/service/api/content-system-mapping-candidate.api.service';

type ExperienceStudioMappingCandidateState = {
    isLoading: boolean;
    hasLoaded: boolean;
    loadError: string | null;
    candidatesBySource: Record<string, ContentSystemMappingCandidate[]>;
};

/**
 * @private
 * @sw-package discovery
 */
const experienceStudioMappingCandidateStore = Shopware.Store.register({
    id: 'experienceStudioMappingCandidate',

    state: (): ExperienceStudioMappingCandidateState => ({
        isLoading: false,
        hasLoaded: false,
        loadError: null,
        candidatesBySource: {},
    }),

    getters: {
        /**
         * The catalogue of a layout's root source or of the item source of a repeated slot; both are keyed alike.
         */
        getBySource: (state) => {
            return (source: string | null): ContentSystemMappingCandidate[] => {
                if (source === null) {
                    return [];
                }

                return state.candidatesBySource[source] ?? [];
            };
        },
    },

    actions: {
        async loadMappingCandidates(force = false): Promise<void> {
            if (this.isLoading) {
                return;
            }

            if (this.hasLoaded && !force) {
                return;
            }

            this.isLoading = true;
            this.loadError = null;

            try {
                const service = Shopware.Service('contentSystemMappingCandidateService');
                this.candidatesBySource = await service.getMappingCandidates();
                this.hasLoaded = true;
            } catch (error) {
                this.candidatesBySource = {};
                this.hasLoaded = false;
                this.loadError = (error as Error)?.message ?? 'Failed to load content system mapping candidates.';
            } finally {
                this.isLoading = false;
            }
        },
    },
});

/**
 * @private
 */
export type ExperienceStudioMappingCandidateStore = ReturnType<typeof experienceStudioMappingCandidateStore>;

/**
 * @private
 */
export default experienceStudioMappingCandidateStore;
