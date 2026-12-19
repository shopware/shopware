/**
 * @sw-package discovery
 */
import useLayoutOverviewDisplayMode from './use-layout-overview-display-mode';

const DISPLAY_MODE_KEY = 'experience-studio.overview.displayMode';

function userConfigService() {
    return Shopware.Service('userConfigService') as unknown as { search: jest.Mock; upsert: jest.Mock };
}

describe('module/sw-experience-studio/composables/use-layout-overview-display-mode', () => {
    /** @characterization */
    it('shows the table to a user who did not choose yet', async () => {
        const { displayMode, loadDisplayMode } = useLayoutOverviewDisplayMode();

        expect(displayMode.value).toBe('table');

        await loadDisplayMode();

        expect(userConfigService().search).toHaveBeenCalledWith([DISPLAY_MODE_KEY]);
        expect(displayMode.value).toBe('table');
    });

    /** @characterization */
    it('shows the stored choice', async () => {
        userConfigService().search.mockResolvedValueOnce({ data: { [DISPLAY_MODE_KEY]: ['grid'] } });
        const { displayMode, loadDisplayMode } = useLayoutOverviewDisplayMode();

        await loadDisplayMode();

        expect(displayMode.value).toBe('grid');
    });

    /** @characterization */
    it('keeps the table for a stored value that is no display mode', async () => {
        userConfigService().search.mockResolvedValueOnce({ data: { [DISPLAY_MODE_KEY]: ['list'] } });
        const { displayMode, loadDisplayMode } = useLayoutOverviewDisplayMode();

        await loadDisplayMode();

        expect(displayMode.value).toBe('table');
    });

    /** @characterization */
    it('keeps the table when the choice cannot be loaded', async () => {
        userConfigService().search.mockRejectedValueOnce(new Error('Network Error'));
        const { displayMode, loadDisplayMode } = useLayoutOverviewDisplayMode();

        await loadDisplayMode();

        expect(displayMode.value).toBe('table');
    });

    /** @characterization */
    it('shows and stores a different choice', async () => {
        const { displayMode, setDisplayMode } = useLayoutOverviewDisplayMode();

        await setDisplayMode('grid');

        expect(displayMode.value).toBe('grid');
        expect(userConfigService().upsert).toHaveBeenCalledWith({ [DISPLAY_MODE_KEY]: ['grid'] });
    });

    /** @characterization */
    it('stores nothing for the display mode that is shown already', async () => {
        const { setDisplayMode } = useLayoutOverviewDisplayMode();

        await setDisplayMode('table');

        expect(userConfigService().upsert).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('keeps a choice for this visit when it cannot be stored', async () => {
        userConfigService().upsert.mockRejectedValueOnce(new Error('Network Error'));
        const { displayMode, setDisplayMode } = useLayoutOverviewDisplayMode();

        await setDisplayMode('grid');

        expect(displayMode.value).toBe('grid');
    });
});
