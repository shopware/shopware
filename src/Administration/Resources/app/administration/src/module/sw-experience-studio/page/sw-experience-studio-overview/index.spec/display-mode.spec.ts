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

    /** @characterization */
    it('shows the table to a user who did not choose between grid and table yet', async () => {
        view = await mountOverview({ items: [summerSale] });

        expect(view.wrapper.find('.sw-experience-studio-overview-table').exists()).toBe(true);
        expect(view.wrapper.find('.sw-experience-studio-overview-grid').exists()).toBe(false);
        expect(view.userConfigService.upsert).not.toHaveBeenCalled();
    });

    /**
     * The grid and the table show the same selection and the same actions.
     * @behavior
     */
    it('has the same checked items and actions in the grid as in the table', async () => {
        jest.spyOn(Shopware.Store.get('notification'), 'createNotification').mockReturnValue(null);
        view = await mountOverview({
            items: [summerSale, inspiration, productDetail],
            parts: [
                'sw-experience-studio-overview-bulk-bar',
                'sw-experience-studio-overview-label-menu',
                'sw-experience-studio-overview-label-chip',
                'sw-experience-studio-overview-item-menu',
            ],
        });
        const check = async (id: string) => {
            await view.wrapper.get(`[data-check-item="${id}"] input`).setValue(true);
            await flushPromises();
        };
        const checkedCards = () =>
            view.wrapper
                .findAll('.sw-experience-studio-overview-card.is--checked .sw-experience-studio-overview-card__name')
                .map((name) => name.text());

        await check('summer-sale');
        await view.wrapper.get('[data-display="grid"]').trigger('click');
        await flushPromises();

        const grid = view.wrapper.get('.sw-experience-studio-overview-grid');
        expect(grid.find('.sw-experience-studio-overview-grid__bulk .sw-experience-studio-overview-bulk-bar').exists()).toBe(
            true,
        );
        expect(checkedCards()).toEqual(['Summer sale']);
        expect(grid.findAll('.sw-experience-studio-overview-card .sw-experience-studio-overview-item-menu')).toHaveLength(3);

        await check('inspiration');
        expect(checkedCards()).toEqual(['Summer sale', 'Inspiration']);

        await view.wrapper.get('[data-display="table"]').trigger('click');
        await flushPromises();
        expect(view.wrapper.findAll('.sw-experience-studio-overview-table__row.is--checked')).toHaveLength(2);
    });

    /**
     * The Overview does not show an action that the merchant may not use, in the grid as in the table.
     * @behavior
     */
    it('has no checkboxes and no menus in the grid for a merchant who may use none of their actions', async () => {
        view = await mountOverview({
            items: [summerSale, inspiration],
            userConfig: { [DISPLAY_MODE_KEY]: ['grid'] },
            privileges: ['experience_studio.viewer'],
            parts: ['sw-experience-studio-overview-item-menu'],
        });

        expect(view.wrapper.find('.sw-experience-studio-overview-grid').exists()).toBe(true);
        expect(view.wrapper.find('[data-check-item]').exists()).toBe(false);
        expect(view.wrapper.find('.sw-experience-studio-overview-item-menu').exists()).toBe(false);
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
