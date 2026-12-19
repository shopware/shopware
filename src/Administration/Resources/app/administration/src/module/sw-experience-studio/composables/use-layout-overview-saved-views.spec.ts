/**
 * @sw-package discovery
 */
import type { ContentSystemLayoutOverviewSavedView } from 'src/core/service/api/content-system-layout-overview-view.api.service';
import useLayoutOverviewSavedViews from './use-layout-overview-saved-views';

const PUBLISHED: ContentSystemLayoutOverviewSavedView = {
    id: 'a'.repeat(32),
    name: 'Published',
    shared: true,
    isOwner: false,
    state: {
        baseView: 'all',
        filter: { kinds: [], statuses: ['published'], recent: false, unused: false },
        sort: null,
        columns: null,
    },
    createdAt: '2026-11-01T09:00:00.000+00:00',
    updatedAt: null,
};

const getViews = jest.fn<Promise<ContentSystemLayoutOverviewSavedView[]>, []>();

describe('module/sw-experience-studio/composables/use-layout-overview-saved-views', () => {
    beforeEach(() => {
        jest.spyOn(Shopware, 'Service').mockImplementation(((name: string) => {
            return { contentSystemLayoutOverviewViewService: { getViews } }[name];
        }) as never);
    });

    afterEach(() => {
        getViews.mockReset();
        jest.restoreAllMocks();
    });

    /** @characterization */
    it('loads the saved views', async () => {
        getViews.mockResolvedValueOnce([PUBLISHED]);
        const { savedViews, loadSavedViews } = useLayoutOverviewSavedViews();

        expect(savedViews.value).toEqual([]);

        await loadSavedViews();

        expect(savedViews.value).toEqual([PUBLISHED]);
    });

    /** @characterization */
    it('leaves the saved views out when the request fails', async () => {
        getViews.mockResolvedValueOnce([PUBLISHED]).mockRejectedValueOnce(new Error('Network Error'));
        const { savedViews, loadSavedViews } = useLayoutOverviewSavedViews();

        await loadSavedViews();
        await loadSavedViews();

        expect(savedViews.value).toEqual([]);
    });
});
