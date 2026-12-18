import type { ContentSystemLayoutCopyResponse } from 'src/core/service/api/content-system-layout-overview.api.service';
import { menu, mountWithItemMenu } from './item-menu.fixtures';

const SNIPPETS = 'sw-experience-studio.overview.itemMenu';

/** The Overview with a copy that runs until the spec finishes it, and the messages it shows. */
async function mountWithRunningCopy(query: Record<string, string> = {}) {
    const view = await mountWithItemMenu(query);
    const notify = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
    const copyOnServer = view.overviewService.copy.getMockImplementation() as unknown as (
        id: string,
    ) => Promise<ContentSystemLayoutCopyResponse>;
    let finishCopy: () => Promise<void> = () => Promise.resolve();

    view.overviewService.copy.mockImplementationOnce(
        (id: string) =>
            new Promise<ContentSystemLayoutCopyResponse>((resolve) => {
                finishCopy = async () => {
                    resolve(await copyOnServer(id));
                    await flushPromises();
                };
            }),
    );

    return {
        ...view,
        finishCopy: () => finishCopy(),
        copyInDetails: async () => {
            (view.details().find(menu('duplicate')).element as HTMLElement).click();
            await flushPromises();
        },
        messages: () =>
            notify.mock.calls.map(([notification]) => `${notification.variant}: ${String(notification.message)}`),
    };
}

/**
 * The Overview copies an item with the menu of a row, a card or the details, see rule R4 of
 * specs/content/experience-studio/layout-management.md. The Overview runs the copy, not the menu: the menu of the
 * details goes with the details.
 */
describe('src/module/sw-experience-studio/page/sw-experience-studio-overview (copy)', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('tells that it added the copy of a page, which has no landing page @spec:ES-MANAGE-044', async () => {
        const view = await mountWithRunningCopy();

        await view.selectAction('black-week', 'duplicate');
        await view.finishCopy();

        expect(view.overviewService.copy).toHaveBeenCalledWith('black-week');
        expect(view.messages()).toEqual([
            `success: ${SNIPPETS}.copied {"name":"Black Week (Copy)"} ${SNIPPETS}.copiedWithoutLandingPage`,
        ]);
        expect(view.listedNames()).toContain('Black Week (Copy)');
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('tells that the copy does not have the unpublished changes of the original', async () => {
        const view = await mountWithRunningCopy();
        view.overviewService.copy.mockReset();
        view.overviewService.copy.mockResolvedValueOnce({
            id: 'product-detail-wide-copy',
            name: 'Product Detail Wide (Copy)',
            originalHasUnpublishedChanges: true,
        });

        await view.selectAction('product-detail-wide', 'duplicate');

        expect(view.messages()).toEqual([
            `success: ${SNIPPETS}.copied {"name":"Product Detail Wide (Copy)"} ${SNIPPETS}.copiedWithoutChanges {"name":"Product Detail Wide"}`,
        ]);
    });

    /**
     * The details show the next item when the merchant selects one while the copy runs.
     * @characterization
     */
    it('tells about the copied item when the merchant selects a different item while the copy runs', async () => {
        const view = await mountWithRunningCopy({ selected: 'black-week' });

        await view.copyInDetails();
        await view.selectItem('product-detail-wide');
        await view.finishCopy();

        expect(view.messages()).toEqual([
            `success: ${SNIPPETS}.copied {"name":"Black Week (Copy)"} ${SNIPPETS}.copiedWithoutLandingPage`,
        ]);
    });

    /**
     * The menu of the details goes with the details, but the copy finishes and the list shows it.
     * @characterization
     */
    it('lists the copy when the merchant closes the details while the copy runs', async () => {
        const view = await mountWithRunningCopy({ selected: 'black-week' });

        await view.copyInDetails();
        await view.click('.sw-experience-studio-overview-details__close');
        await view.finishCopy();

        expect(view.listedNames()).toContain('Black Week (Copy)');
        expect(view.route.query.selected).toBe('black-week-copy');
    });

    /**
     * A second copy of the item waits until the first one ends.
     * @characterization
     */
    it('disables the menu of the item while the Overview copies it', async () => {
        const view = await mountWithRunningCopy({ selected: 'black-week' });
        const trigger = () => view.details().get(menu('trigger')).attributes('disabled');

        expect(trigger()).toBeUndefined();

        await view.copyInDetails();

        expect(trigger()).toBeDefined();

        await view.finishCopy();

        expect(view.overviewService.copy).toHaveBeenCalledTimes(1);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it.each([
        [
            'a different user deleted the item',
            { response: { status: 404, data: { errors: [{ code: 'CONTENT_SYSTEM__CONTENT_LAYOUT_NOT_FOUND' }] } } },
            'warning: sw-experience-studio.overview.itemMenu.notFound {"name":"Black Week"}',
            1,
        ],
        [
            'the copy fails',
            { response: { status: 500, data: { errors: [{ code: 'FRAMEWORK__WRITE_ERROR' }] } } },
            'error: sw-experience-studio.overview.itemMenu.copyFailed {"name":"Black Week"}',
            0,
        ],
    ])('tells which item it could not copy when %s', async (_, error, message, reloads) => {
        const view = await mountWithRunningCopy();
        view.overviewService.copy.mockReset();
        view.overviewService.copy.mockRejectedValueOnce(error);
        const loadsBefore = view.overviewService.getOverview.mock.calls.length;

        await view.selectAction('black-week', 'duplicate');

        expect(view.messages()).toEqual([message]);
        expect(view.overviewService.getOverview.mock.calls.length - loadsBefore).toBe(reloads);
    });
});
