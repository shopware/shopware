import { getExperienceStudioShellStore } from '../../../store/experience-studio-shell.store';
import { DISPLAY_MODE_KEY, mountOverview, overviewItem, translateWithValues } from './overview-page.fixtures';

const LIMIT_MESSAGE = 'sw-experience-studio.overview.bulk.limitReached {"count":500}';

/** 600 items with the ids `item-001` to `item-600`, listed in this order. */
const ITEMS = Array.from({ length: 600 }, (_value, index) => {
    return overviewItem({ name: `Item ${String(index + 1).padStart(3, '0')}` });
});

/**
 * The merchant selects at most 500 items in the table of the Overview, see rule R15 of
 * specs/content/experience-studio/layout-management.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
 */
describe('src/module/sw-experience-studio/page/sw-experience-studio-overview (selection limit)', () => {
    let view: Awaited<ReturnType<typeof mountOverview>>;

    afterEach(() => {
        view?.wrapper.unmount();
        jest.restoreAllMocks();
        getExperienceStudioShellStore().$reset();
    });

    /** @behavior */
    it('does not select an item when 500 items are selected, and tells the merchant @spec:ES-MANAGE-049', async () => {
        const notify = jest.spyOn(Shopware.Store.get('notification'), 'createNotification').mockReturnValue(null);
        view = await mountOverview({
            items: ITEMS,
            query: { limit: '50' },
            userConfig: { [DISPLAY_MODE_KEY]: ['table'] },
            translate: translateWithValues,
        });
        const openPage = async (page: number): Promise<void> => {
            view.route.query = { limit: '50', page: String(page) };
            await flushPromises();
        };
        const checkbox = (id: string) => view.wrapper.get<HTMLInputElement>(`[data-check-item="${id}"] input`);
        const check = async (id: string, checked = true): Promise<void> => {
            await checkbox(id).setValue(checked);
            await flushPromises();
        };
        const checkPage = async (): Promise<void> => {
            await view.wrapper.get('.sw-experience-studio-overview-table__check-all input').setValue(true);
            await flushPromises();
        };
        const limitMessages = () => notify.mock.calls.filter(([notification]) => notification.message === LIMIT_MESSAGE);

        for (let page = 1; page <= 10; page += 1) {
            await openPage(page);
            await checkPage();
        }

        expect(limitMessages()).toHaveLength(0);

        await openPage(11);
        await check('item-501');

        expect(checkbox('item-501').element.checked).toBe(false);
        expect(view.wrapper.find('.sw-experience-studio-overview-table__row.is--checked').exists()).toBe(false);
        expect(limitMessages()).toHaveLength(1);

        await openPage(10);
        await check('item-500', false);
        await openPage(11);
        await check('item-501');

        expect(checkbox('item-501').element.checked).toBe(true);
        expect(limitMessages()).toHaveLength(1);

        // 500 items are selected again, so a further item stays unselected.
        await check('item-502');

        expect(checkbox('item-502').element.checked).toBe(false);
        expect(limitMessages()).toHaveLength(2);
        // Ten pages of 50 rows, the largest page, render before the limit applies: more than the default of five
        // seconds when the machine is busy.
    }, 20_000);
});
