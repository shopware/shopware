/**
 * @sw-package discovery
 */
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import useLayoutOverviewLabels from './use-layout-overview-labels';

const SALE: ContentSystemLayoutLabel = { id: 'a'.repeat(32), name: 'Sale', color: 'red', itemCount: 3 };

const getLabels = jest.fn<Promise<ContentSystemLayoutLabel[]>, []>();

describe('module/sw-experience-studio/composables/use-layout-overview-labels', () => {
    beforeEach(() => {
        jest.spyOn(Shopware, 'Service').mockImplementation(((name: string) => {
            return { contentSystemLayoutLabelService: { getLabels } }[name];
        }) as never);
    });

    afterEach(() => {
        getLabels.mockReset();
        jest.restoreAllMocks();
    });

    /** @characterization */
    it('has no labels until they are loaded', async () => {
        getLabels.mockResolvedValueOnce([SALE]);
        const { labels, hasLoadedLabels, loadLabels } = useLayoutOverviewLabels();

        expect(labels.value).toEqual([]);
        expect(hasLoadedLabels.value).toBe(false);

        await loadLabels();

        expect(labels.value).toEqual([SALE]);
        expect(hasLoadedLabels.value).toBe(true);
    });

    /**
     * Without the labels, the filter by label cannot tell which of its labels a user deleted, so it keeps all of them.
     * @characterization
     */
    it('leaves the labels out and counts them as not loaded when the request fails', async () => {
        getLabels.mockResolvedValueOnce([SALE]).mockRejectedValueOnce(new Error('Network Error'));
        const { labels, hasLoadedLabels, loadLabels } = useLayoutOverviewLabels();

        await loadLabels();
        await loadLabels();

        expect(labels.value).toEqual([]);
        expect(hasLoadedLabels.value).toBe(false);
    });
});
