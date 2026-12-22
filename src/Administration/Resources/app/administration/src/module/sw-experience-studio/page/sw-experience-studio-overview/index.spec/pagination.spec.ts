import type { LocationQuery } from 'vue-router';
import { LAYOUT_OVERVIEW_SEARCH_DELAY } from '../../../util/layout-overview-request.util';
import { DISPLAY_MODE_KEY, mountOverview, overviewItem } from './overview-page.fixtures';

/** The id of the page with the number, in the format of an id. */
const pageId = (number: number) => String(number).padStart(32, '0');

/** The pages "Page 01" to "Page 30"; "Page 01" has the latest edit, so the Overview lists them in this order. */
const PAGES = Array.from({ length: 30 }, (_, index) => {
    const number = index + 1;

    return overviewItem({
        id: pageId(number),
        name: `Page ${String(number).padStart(2, '0')}`,
        lastEditedAt: new Date(Date.UTC(2026, 11, 1) - number * 60_000).toISOString(),
        usage: 1,
    });
});
const ids = (from: number, to: number) => Array.from({ length: to - from + 1 }, (_, index) => pageId(from + index));

interface Setup {
    displayMode?: 'grid' | 'table';
    waitForTyping?: boolean;
}

/** Mounts the Overview with 30 pages, and a pagination whose buttons emit what the merchant can choose. */
async function mountWithPagination(query: LocationQuery = {}, { displayMode = 'table', waitForTyping = false }: Setup = {}) {
    const view = await mountOverview({
        items: PAGES,
        query,
        userConfig: { [DISPLAY_MODE_KEY]: [displayMode] },
        waitForTyping,
        stubs: {
            // Names the page it shows, and its buttons emit what the merchant can choose.
            'sw-pagination': {
                props: [
                    'page',
                    'limit',
                    'total',
                    'steps',
                ],
                emits: ['page-change'],
                template: `<div class="pagination" :data-page="page" :data-limit="limit" :data-total="total" :data-steps="steps.join(',')">
                    <button type="button" class="to-page-2" @click="$emit('page-change', { page: 2, limit })"></button>
                    <button type="button" class="to-page-3" @click="$emit('page-change', { page: 3, limit })"></button>
                    <button type="button" class="to-limit-10" @click="$emit('page-change', { page: 1, limit: 10 })"></button>
                </div>`,
            },
            'mt-checkbox': {
                props: [
                    'modelValue',
                    'partial',
                ],
                emits: ['update:modelValue'],
                template:
                    '<input type="checkbox" :checked="modelValue" :data-partial="partial" @change="$emit(\'update:modelValue\', $event.target.checked)">',
            },
        },
    });

    return {
        ...view,
        itemIds: () => view.wrapper.findAll('[data-item-id]').map((item) => item.attributes('data-item-id')),
        pagination: () => view.wrapper.get('.pagination'),
        checkAll: () => view.wrapper.get<HTMLInputElement>('.sw-experience-studio-overview-table__check-all'),
        checkedIds: () =>
            view.wrapper
                .findAll<HTMLInputElement>('[data-check-item]')
                .filter((checkbox) => checkbox.element.checked)
                .map((checkbox) => checkbox.attributes('data-check-item')),
    };
}

/**
 * The Overview shows its list in pages of 10, 25 or 50 items, with the pagination of the other lists of the
 * Administration. The server lists the page, see LayoutOverviewListingTest.
 */
describe('src/module/sw-experience-studio/page/sw-experience-studio-overview (pagination)', () => {
    afterEach(() => {
        jest.restoreAllMocks();
        document.body.innerHTML = '';
    });

    /** @characterization */
    it.each([
        'grid',
        'table',
    ] as const)('shows the first 25 items in the %s and offers 10, 25 or 50 items on each page', async (displayMode) => {
        const view = await mountWithPagination({}, { displayMode });

        expect(view.overviewService.getOverview).toHaveBeenCalledTimes(1);
        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(expect.objectContaining({ page: 1, limit: 25 }));
        expect(view.itemIds()).toEqual(ids(1, 25));
        expect(view.pagination().attributes()).toEqual(
            expect.objectContaining({ 'data-page': '1', 'data-limit': '25', 'data-total': '30', 'data-steps': '10,25,50' }),
        );
    });

    /** @characterization */
    it('loads a different page as a step of the browser history, and fewer items on each page', async () => {
        const view = await mountWithPagination();

        await view.click('.to-page-2');

        expect(view.router.push).toHaveBeenLastCalledWith(expect.objectContaining({ query: { page: '2' } }));
        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(expect.objectContaining({ page: 2, limit: 25 }));
        expect(view.itemIds()).toEqual(ids(26, 30));
        expect(view.pagination().attributes('data-page')).toBe('2');

        await view.click('.to-limit-10');

        expect(view.route.query).toEqual({ limit: '10' });
        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(expect.objectContaining({ page: 1, limit: 10 }));
        expect(view.itemIds()).toEqual(ids(1, 10));
    });

    /** @characterization */
    it('names the last page in the route when the route names a page after it, without loading it again', async () => {
        const view = await mountWithPagination({ page: '5', limit: '10' });

        expect(view.route.query).toEqual({ page: '3', limit: '10' });
        expect(view.router.replace).toHaveBeenCalledTimes(1);
        expect(view.overviewService.getOverview).toHaveBeenCalledTimes(1);
        expect(view.itemIds()).toEqual(ids(21, 30));
    });

    /**
     * The pagination names the last page by itself when the list has fewer pages than the route names. The route names
     * this page already, so a history step for it made the back button seem to do nothing once.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('adds no history step when the pagination names the page that the server listed', async () => {
        const view = await mountWithPagination({ page: '5', limit: '10' });

        await view.click('.to-page-3');

        expect(view.router.push).not.toHaveBeenCalled();
        expect(view.route.query).toEqual({ page: '3', limit: '10' });

        await view.click('.to-page-2');

        expect(view.router.push).toHaveBeenCalledTimes(1);
        expect(view.route.query).toEqual({ page: '2', limit: '10' });
    });

    /** @characterization */
    it('starts at the first page after a different search, and keeps the number of items in a different view', async () => {
        const view = await mountWithPagination({ page: '2', limit: '10' });

        expect(view.itemIds()).toEqual(ids(11, 20));

        await view.wrapper.get('.search-stub').setValue('Page 1');
        await flushPromises();

        expect(view.route.query).toEqual({ limit: '10', search: 'Page 1' });
        expect(view.itemIds()).toEqual(ids(10, 19));

        await view.click('.to-page-2');
        await view.selectView('landing_page');

        expect(view.route.query).toEqual({ view: 'landing_page', limit: '10' });
        expect(view.itemIds()).toEqual(ids(1, 10));
    });

    /**
     * A response that arrived after the merchant opened the editor wrote its page into the route, which showed the
     * Overview again.
     * @characterization
     */
    it('leaves the route alone when the page of a different route arrives', async () => {
        const view = await mountWithPagination({ limit: '10' });
        const answer = view.overviewService.getOverview.getMockImplementation()!;
        let arrive = (): void => undefined;

        view.overviewService.getOverview.mockImplementationOnce((request) => {
            return new Promise((resolve) => {
                arrive = () => resolve(answer(request));
            });
        });

        // The route names a page after the last one, so the server answers the last page.
        view.route.query = { page: '9', limit: '10' };
        await flushPromises();
        view.route.name = 'sw.experience.studio.detail';
        view.route.query = {};
        await flushPromises();
        view.router.replace.mockClear();

        arrive();
        await flushPromises();

        expect(view.router.replace).not.toHaveBeenCalled();
        expect(view.route.name).toBe('sw.experience.studio.detail');
    });

    /** @characterization */
    it('loads the search once the merchant stops typing', async () => {
        const view = await mountWithPagination({}, { waitForTyping: true });
        const search = view.wrapper.get('.search-stub');

        await search.setValue('P');
        await search.setValue('Pa');
        await search.setValue('Page 3');

        expect(view.route.query).toEqual({ search: 'Page 3' });
        expect(view.overviewService.getOverview).toHaveBeenCalledTimes(1);

        await new Promise((resolve) => {
            setTimeout(resolve, LAYOUT_OVERVIEW_SEARCH_DELAY + 50);
        });
        await flushPromises();

        expect(view.overviewService.getOverview).toHaveBeenCalledTimes(2);
        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(expect.objectContaining({ term: 'Page 3' }));
        expect(view.itemIds()).toEqual(ids(30, 30));
    });

    /** @characterization */
    it('shows the details of the selected item also when the list shows a different page', async () => {
        const view = await mountWithPagination({ selected: pageId(27) });

        expect(view.overviewService.getOverview).toHaveBeenLastCalledWith(
            expect.objectContaining({ page: 1, selectedId: pageId(27) }),
        );
        expect(view.itemIds()).not.toContain(pageId(27));
        expect(view.wrapper.get('.sw-experience-studio-overview-details').text()).toContain('Page 27');
    });

    /** @characterization */
    it('selects the items of the page with the head checkbox, and keeps the items of other pages selected', async () => {
        const view = await mountWithPagination({ limit: '10' });

        await view.checkAll().setValue(true);

        expect(view.checkedIds()).toEqual(ids(1, 10));
        expect(view.checkAll().element.checked).toBe(true);

        await view.click('.to-page-2');

        expect(view.checkedIds()).toEqual([]);
        expect(view.checkAll().element.checked).toBe(false);

        await view.wrapper.get(`[data-check-item="${pageId(11)}"]`).setValue(true);

        expect(view.checkAll().attributes('data-partial')).toBe('true');

        await view.checkAll().setValue(true);
        await view.checkAll().setValue(false);
        view.route.query = { limit: '10' };
        await flushPromises();

        expect(view.checkedIds()).toEqual(ids(1, 10));
    });

    /** @characterization */
    it('moves with the arrow keys within the page', async () => {
        const view = await mountWithPagination({ limit: '10', selected: pageId(9) });

        await view.wrapper.get(`[data-item-id="${pageId(9)}"]`).trigger('keydown', { key: 'ArrowDown' });
        await flushPromises();

        expect(view.route.query).toEqual({ limit: '10', selected: pageId(10) });
        expect(document.activeElement).toBe(view.wrapper.get(`[data-item-id="${pageId(10)}"]`).element);

        await view.wrapper.get(`[data-item-id="${pageId(10)}"]`).trigger('keydown', { key: 'ArrowDown' });
        await flushPromises();

        expect(view.route.query).toEqual({ limit: '10', selected: pageId(10) });
        expect(view.overviewService.getOverview).toHaveBeenCalledTimes(1);
    });
});
