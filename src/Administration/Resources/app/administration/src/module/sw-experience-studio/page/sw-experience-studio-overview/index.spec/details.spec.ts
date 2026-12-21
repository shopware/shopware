import { getExperienceStudioShellStore } from '../../../store/experience-studio-shell.store';
import {
    DISPLAY_MODE_KEY,
    mountOverview,
    OVERVIEW_ITEMS,
    overviewItem,
    translateWithValues,
} from './overview-page.fixtures';

/**
 * The behaviour is agreed in specs/content/experience-studio/layout-overview.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/page/sw-experience-studio-overview details', () => {
    let view: Awaited<ReturnType<typeof mountOverview>>;

    const { summerSale, inspiration, productDetail, productDetailWide } = OVERVIEW_ITEMS;

    afterEach(() => {
        view?.wrapper.unmount();
        jest.restoreAllMocks();
        getExperienceStudioShellStore().$reset();
    });

    /** @behavior */
    it('shows the information about the selected item next to the list @spec:ES-OVERVIEW-029', async () => {
        view = await mountOverview({ items: [productDetail, productDetailWide], translate: translateWithValues });

        await view.selectView('product');
        await view.selectItem('product-detail-wide');

        const detail = (name: string) => view.details().get(`[data-detail="${name}"]`);
        const detailsName = () => view.details().get('.sw-experience-studio-overview-details__name-text').text();

        expect(detailsName()).toBe('Product Detail Wide');
        expect(detail('kind').text()).toBe('sw-experience-studio.overview.kind.product');
        expect(detail('status').text()).toBe('sw-experience-studio.overview.status.published');
        expect(detail('usage').text()).toBe('sw-experience-studio.overview.usage.product {"count":68}');
        expect(detail('default').text()).toBe('sw-experience-studio.overview.default.none');
        expect(detail('assigned').text()).toBe('sw-experience-studio.overview.assigned.product {"count":68}');
        expect(detail('lastEdit').get('time').attributes('datetime')).toBe(productDetailWide.lastEditedAt);
        expect(detail('created').get('time').attributes('datetime')).toBe(productDetailWide.createdAt);
        expect(view.listedNames()).toEqual(['Product Detail', 'Product Detail Wide']);

        await view.selectItem('product-detail');

        expect(detailsName()).toBe('Product Detail');
        expect(detail('default').text()).toBe('sw-experience-studio.overview.default.all');
        // The default row tells what the usage of a default would only repeat.
        expect(view.details().find('[data-detail="usage"]').exists()).toBe(false);
        expect(detail('assigned').text()).toBe('sw-experience-studio.overview.assigned.product {"count":7}');
    });

    /** @behavior */
    it('names the sales channels in which a template is the default', async () => {
        const b2b = overviewItem({
            name: 'Product Detail B2B',
            kind: 'product',
            usage: 0,
            defaultSalesChannels: [{ id: 'b2b', name: 'Madame Pinsel B2B' }],
        });
        const translate = (key: string, parameters?: Record<string, unknown>) => {
            return typeof parameters?.salesChannels === 'string' ? `${key}: ${parameters.salesChannels}` : key;
        };

        view = await mountOverview({ items: [b2b], translate });
        await view.selectItem('product-detail-b2b');

        expect(view.details().get('[data-detail="default"]').text()).toBe(
            'sw-experience-studio.overview.default.salesChannels: Madame Pinsel B2B',
        );
    });

    /** @behavior */
    it('puts the focus on the details when the keyboard opens an item, and keeps it on the item for a mouse click', async () => {
        view = await mountOverview({ items: [summerSale, inspiration] });

        // A button has the focus when it is clicked, with the mouse as with the keyboard.
        const click = (id: string, detail: number) => {
            const button = view.itemButton(id).element as HTMLButtonElement;

            button.focus();
            button.dispatchEvent(new MouseEvent('click', { bubbles: true, detail }));
        };

        click('summer-sale', 1);
        await flushPromises();

        expect(view.details().get('h2').text()).toBe('Summer sale');
        expect(document.activeElement).toBe(view.itemButton('summer-sale').element);

        // Enter and Space on a button fire a click that counts no clicks.
        click('inspiration', 0);
        await flushPromises();

        expect(view.details().get('h2').text()).toBe('Inspiration');
        expect(view.details().get('h2').attributes('tabindex')).toBe('-1');
        expect(document.activeElement).toBe(view.details().get('h2').element);
    });

    /** @behavior */
    it('puts the focus back on the item when the close button closes the details', async () => {
        view = await mountOverview({ items: [summerSale, inspiration] });

        await view.selectItem('inspiration');
        await view.details().get('.sw-experience-studio-overview-details__close').trigger('click');
        await flushPromises();

        expect(view.details().exists()).toBe(false);
        expect(document.activeElement).toBe(view.itemButton('inspiration').element);
    });

    /** @characterization */
    it('closes the details with Escape and keeps the focus on the item', async () => {
        view = await mountOverview({ items: [summerSale, inspiration] });

        await view.selectItem('summer-sale');
        expect(view.details().exists()).toBe(true);

        await view.details().trigger('keydown', { key: 'Escape' });
        await flushPromises();

        expect(view.route.query).toEqual({});
        expect(document.activeElement).toBe(view.itemButton('summer-sale').element);
    });

    /** @behavior */
    it('selects the next item and opens the editor with the keyboard @spec:ES-OVERVIEW-030', async () => {
        view = await mountOverview({
            items: [summerSale, inspiration],
            userConfig: { [DISPLAY_MODE_KEY]: ['table'] },
        });

        expect(view.listedNames()).toEqual(['Summer sale', 'Inspiration']);
        await view.selectItem('summer-sale');
        expect(view.details().text()).toContain('Summer sale');

        await view.itemButton('summer-sale').trigger('keydown', { key: 'ArrowDown' });
        await flushPromises();

        expect(view.itemButton('inspiration').attributes('aria-pressed')).toBe('true');
        expect(view.details().get('h2').text()).toBe('Inspiration');
        expect(document.activeElement).toBe(view.itemButton('inspiration').element);

        await view.itemButton('inspiration').trigger('keydown', { key: 'Enter', ctrlKey: true });

        expect(view.router.push).toHaveBeenLastCalledWith({
            name: 'sw.experience.studio.detail',
            params: { id: 'inspiration' },
        });
    });

    /** @behavior */
    it('opens the selected item in the editor and remembers the Overview for the way back', async () => {
        view = await mountOverview({ items: [summerSale, inspiration] });

        await view.selectView('landing_page');
        await view.search('sale');
        await view.selectItem('summer-sale');
        await view.wrapper.get('.sw-experience-studio-overview-details__edit-design').trigger('click');

        expect(view.router.push).toHaveBeenLastCalledWith({
            name: 'sw.experience.studio.detail',
            params: { id: 'summer-sale' },
        });
        expect(getExperienceStudioShellStore().overviewQuery).toEqual({
            view: 'landing_page',
            search: 'sale',
            selected: 'summer-sale',
        });
    });

    /** @behavior */
    it('opens the preview of the selected item in a new browser tab and keeps the Overview @spec:ES-PREVIEW-TAB-027 @spec:ES-OVERVIEW-049', async () => {
        const openWindow = jest.spyOn(window, 'open').mockReturnValue(null);
        view = await mountOverview({ items: [summerSale, inspiration] });

        await view.selectItem('summer-sale');
        view.router.push.mockClear();
        await view.wrapper.get('.sw-experience-studio-overview-details__preview').trigger('click');

        expect(view.router.resolve).toHaveBeenCalledWith({
            name: 'sw.experience.studio.preview',
            params: { layoutId: 'summer-sale' },
        });
        expect(openWindow).toHaveBeenCalledWith('#/sw.experience.studio.preview/summer-sale', '_blank', 'noopener');
        expect(view.router.push).not.toHaveBeenCalled();
        expect(view.wrapper.get('.sw-experience-studio-overview-details__name-text').text()).toBe('Summer sale');
    });

    /**
     * The viewer role of specs/content/experience-studio/layout-management.md allows the preview.
     * @behavior
     */
    it('offers the preview to a user who may only view the Experience Studio', async () => {
        view = await mountOverview({ items: [summerSale], privileges: ['experience_studio.viewer'] });

        await view.selectItem('summer-sale');

        expect(view.wrapper.find('.sw-experience-studio-overview-details__preview').exists()).toBe(true);
    });
});
