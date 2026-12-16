import { getExperienceStudioShellStore } from '../../../store/experience-studio-shell.store';
import { DISPLAY_MODE_KEY, mountOverview, OVERVIEW_ITEMS } from './overview-page.fixtures';

/**
 * The behaviour is agreed in specs/content/experience-studio/layout-overview.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/page/sw-experience-studio-overview grid and table', () => {
    let view: Awaited<ReturnType<typeof mountOverview>>;

    const { summerSale, inspiration, productDetail, productDetailWide, productDetailOld } = OVERVIEW_ITEMS;

    afterEach(() => {
        view?.wrapper.unmount();
        jest.restoreAllMocks();
        getExperienceStudioShellStore().$reset();
    });

    /** @behavior */
    it('keeps the selection between grid and table, and the choice for a different view @spec:ES-OVERVIEW-008', async () => {
        view = await mountOverview({
            items: [summerSale, inspiration, productDetail],
            userConfig: { [DISPLAY_MODE_KEY]: ['grid'] },
        });

        expect(view.wrapper.find('.sw-experience-studio-overview-grid').exists()).toBe(true);
        await view.selectItem('summer-sale');

        await view.wrapper.get('[data-display="table"]').trigger('click');
        await flushPromises();

        expect(view.wrapper.find('.sw-experience-studio-overview-table').exists()).toBe(true);
        expect(view.itemButton('summer-sale').attributes('aria-pressed')).toBe('true');
        expect(view.details().text()).toContain('Summer sale');

        await view.selectView('landing_page');

        expect(view.wrapper.find('.sw-experience-studio-overview-table').exists()).toBe(true);
        expect(view.wrapper.find('.sw-experience-studio-overview-grid').exists()).toBe(false);
    });

    /** @behavior */
    it('keeps the choice between grid and table for each user @spec:ES-OVERVIEW-044', async () => {
        const annasConfig: Record<string, unknown> = { [DISPLAY_MODE_KEY]: ['grid'] };
        const bensConfig: Record<string, unknown> = { [DISPLAY_MODE_KEY]: ['grid'] };

        view = await mountOverview({ items: [summerSale], userConfig: annasConfig });
        expect(view.wrapper.find('.sw-experience-studio-overview-grid').exists()).toBe(true);

        await view.wrapper.get('[data-display="table"]').trigger('click');
        await flushPromises();
        expect(annasConfig).toEqual({ [DISPLAY_MODE_KEY]: ['table'] });
        view.wrapper.unmount();

        // Anna reloads the page, and opens the Overview again on the next day.
        view = await mountOverview({ items: [summerSale], userConfig: annasConfig });
        expect(view.wrapper.find('.sw-experience-studio-overview-table').exists()).toBe(true);
        view.wrapper.unmount();

        view = await mountOverview({ items: [summerSale], userConfig: bensConfig });
        expect(view.wrapper.find('.sw-experience-studio-overview-grid').exists()).toBe(true);
    });

    /** @behavior */
    it('does not change grid or table with the back button', async () => {
        view = await mountOverview({ items: [summerSale, productDetail] });

        await view.selectView('landing_page');
        await view.wrapper.get('[data-display="grid"]').trigger('click');
        await flushPromises();
        await view.goBack();

        expect(view.wrapper.find('.sw-experience-studio-overview-grid').exists()).toBe(true);
    });

    /**
     * The table has the actions on an item and on more than one item, the grid does not have them yet.
     * @characterization
     */
    it('shows the table to a user who did not choose between grid and table yet', async () => {
        view = await mountOverview({ items: [summerSale] });

        expect(view.wrapper.find('.sw-experience-studio-overview-table').exists()).toBe(true);
        expect(view.wrapper.find('.sw-experience-studio-overview-grid').exists()).toBe(false);
        expect(view.userConfigService.upsert).not.toHaveBeenCalled();
    });

    /** @behavior */
    it('sorts the table by a column and reverses the order with a second click', async () => {
        view = await mountOverview({
            items: [productDetail, productDetailWide, productDetailOld],
            userConfig: { [DISPLAY_MODE_KEY]: ['table'] },
        });

        await view.wrapper.get('.sw-experience-studio-overview-table__column-sort[data-column="usage"]').trigger('click');
        await flushPromises();
        expect(view.listedNames()).toEqual(['Product Detail Wide', 'Product Detail', 'Product Detail Old']);

        await view.wrapper.get('.sw-experience-studio-overview-table__column-sort[data-column="usage"]').trigger('click');
        await flushPromises();
        expect(view.listedNames()).toEqual(['Product Detail Old', 'Product Detail', 'Product Detail Wide']);
        expect(view.wrapper.get('th[aria-sort="ascending"]').text()).toBe('sw-experience-studio.overview.sort.usage');
    });
});
