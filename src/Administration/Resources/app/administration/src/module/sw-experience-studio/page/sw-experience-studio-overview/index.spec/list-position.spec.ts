import { mountOverview, OVERVIEW_ITEMS } from './overview-page.fixtures';

const { summerSale, inspiration, productDetail } = OVERVIEW_ITEMS;

/** Mounts the Overview with the list scrolled down; the test environment does not scroll by itself. */
async function mountScrolledDown() {
    const view = await mountOverview({
        items: [summerSale, inspiration, productDetail],
        parts: [
            'sw-experience-studio-overview-item-menu',
            'sw-experience-studio-overview-delete-modal',
        ],
    });
    const list = view.wrapper.get('.sw-experience-studio-overview__list').element;

    Object.defineProperty(list, 'scrollTop', { value: 0, writable: true });
    view.overviewService.delete.mockImplementation((id: string) => {
        view.server.items = view.server.items.filter((entry) => entry.id !== id);

        return Promise.resolve();
    });

    return {
        ...view,
        scrollDown: () => {
            list.scrollTop = 300;
        },
        scrollTop: () => list.scrollTop,
    };
}

/**
 * Where a list starts: a list with different items at the top, so its first items show, and the same list at its
 * place.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/page/sw-experience-studio-overview list position', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /** @behavior */
    it('starts the list at the top after a sort, a search and a different view', async () => {
        const view = await mountScrolledDown();

        view.scrollDown();
        await view.click('.sw-experience-studio-overview-table__column-sort[data-column="usage"]');

        expect(view.route.query.sort).toBe('usage');
        expect(view.scrollTop()).toBe(0);

        view.scrollDown();
        await view.search('Summer');

        expect(view.listedNames()).toEqual(['Summer sale']);
        expect(view.scrollTop()).toBe(0);

        view.scrollDown();
        await view.selectView('product');

        expect(view.listedNames()).toEqual(['Product Detail']);
        expect(view.scrollTop()).toBe(0);
    });

    /** @behavior */
    it('keeps the place in the list after a delete', async () => {
        jest.spyOn(Shopware.Store.get('notification'), 'createNotification').mockReturnValue(null);
        const view = await mountScrolledDown();
        const row = view.itemButton(inspiration.id).element.closest('tr')!;

        view.scrollDown();
        (row.querySelector('.sw-experience-studio-overview-item-menu__delete') as HTMLElement).click();
        await flushPromises();
        await view.click('.sw-experience-studio-overview-delete-modal__confirm');

        expect(view.listedNames()).not.toContain('Inspiration');
        expect(view.scrollTop()).toBe(300);
    });
});
