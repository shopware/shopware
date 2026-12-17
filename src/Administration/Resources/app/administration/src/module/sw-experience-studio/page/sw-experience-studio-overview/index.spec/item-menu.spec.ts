import type { LocationQuery } from 'vue-router';
import type {
    ContentSystemLayoutOverviewItem,
    ContentSystemLayoutOverviewWorkspace,
} from 'src/core/service/api/content-system-layout-overview.api.service';
import { mountOverview, overviewItem, translateWithValues } from './overview-page.fixtures';

const spring: ContentSystemLayoutOverviewWorkspace = {
    id: 'spring',
    name: 'Spring collection 2027',
    itemCount: 1,
    createdAt: '2026-11-20T09:00:00.000+00:00',
    createdBy: null,
};

const blackWeek = overviewItem({ name: 'Black Week', status: 'unpublished_changes', unused: true });
const oldCampaign = overviewItem({
    name: 'Old campaign',
    unused: true,
    workspaces: [{ id: 'spring', name: spring.name, change: 'changed' }],
});
const productDetail = overviewItem({ name: 'Product Detail', kind: 'product', usage: 180, default: true });
const productDetailWide = overviewItem({ name: 'Product Detail Wide', kind: 'product', usage: 68, assignedCount: 68 });

const ALL_PRIVILEGES = [
    'experience_studio.viewer',
    'experience_studio.editor',
    'experience_studio.creator',
    'experience_studio.deleter',
];

const menu = (element: string) => `.sw-experience-studio-overview-item-menu__${element}`;
const modal = (element: string) => `.sw-experience-studio-overview-delete-modal__${element}`;

/** Mounts the Overview with the menu of each item and its delete dialog; the server copies and deletes the items. */
async function mountWithItemMenu(
    query: LocationQuery = {},
    privileges: string[] = ALL_PRIVILEGES,
    items: ContentSystemLayoutOverviewItem[] = [
        blackWeek,
        oldCampaign,
        productDetail,
        productDetailWide,
    ],
) {
    jest.spyOn(Shopware.Store.get('notification'), 'createNotification').mockReturnValue(null);
    const view = await mountOverview({
        items,
        workspaces: [spring],
        query,
        privileges,
        translate: translateWithValues,
        parts: [
            'sw-experience-studio-overview-item-menu',
            'sw-experience-studio-overview-delete-modal',
        ],
    });

    view.overviewService.copy.mockImplementation((id: string) => {
        const original = view.server.items.find((entry) => entry.id === id)!;
        const copy = overviewItem({ ...original, id: `${id}-copy`, name: `${original.name} (Copy)`, default: false });
        view.server.items = [...view.server.items, copy];

        return Promise.resolve({ id: copy.id, name: copy.name, originalHasUnpublishedChanges: false });
    });
    view.overviewService.delete.mockImplementation((id: string) => {
        view.server.items = view.server.items.filter((entry) => entry.id !== id);

        return Promise.resolve();
    });

    const rowOf = (itemId: string) => view.wrapper.get(`[data-item-id="${itemId}"]`).element.closest('tr')!;

    return {
        ...view,
        /** Selects the action of the menu in the row of the item. */
        selectAction: async (itemId: string, action: string): Promise<void> => {
            (rowOf(itemId).querySelector(menu(action)) as HTMLElement).click();
            await flushPromises();
        },
        actionsOf: (itemId: string) =>
            [
                'add-to-workspace',
                'duplicate',
                'delete',
            ].filter((action) => rowOf(itemId).querySelector(menu(action)) !== null),
        /** The actions of the menu in the details of the selected item. */
        actionsInDetails: () =>
            [
                'add-to-workspace',
                'duplicate',
                'delete',
            ].filter((action) => view.details().find(menu(action)).exists()),
        modalText: (element: string) => view.wrapper.find(modal(element)),
        usageOf: (itemId: string) => rowOf(itemId).querySelector('[data-column="usage"]')!.textContent!.trim(),
    };
}

/**
 * The menu of each item in the table of the Overview and what its actions change in the list, see rules R4, R7, R8,
 * R11 and R12 of specs/content/experience-studio/layout-management.md.
 */
describe('src/module/sw-experience-studio/page/sw-experience-studio-overview (item menu)', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('has no column for the menu when the merchant may use none of its actions', async () => {
        const view = await mountWithItemMenu({}, ['experience_studio.viewer']);

        expect(view.wrapper.find('.sw-experience-studio-overview-table__actions').exists()).toBe(false);
        expect(view.wrapper.find('.sw-experience-studio-overview-item-menu').exists()).toBe(false);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('shows the actions of the roles of the merchant in the menu of each item', async () => {
        const editor = await mountWithItemMenu({}, ['experience_studio.viewer', 'experience_studio.editor']);

        expect(editor.actionsOf('black-week')).toEqual(['add-to-workspace']);
        expect(editor.wrapper.findAll(`thead .sw-experience-studio-overview-table__actions`)).toHaveLength(1);
        editor.wrapper.unmount();
        jest.restoreAllMocks();

        const deleter = await mountWithItemMenu({}, ['experience_studio.viewer', 'experience_studio.deleter']);

        expect(deleter.actionsOf('black-week')).toEqual(['delete']);
        deleter.wrapper.unmount();
        jest.restoreAllMocks();

        const everyone = await mountWithItemMenu();

        expect(everyone.actionsOf('black-week')).toEqual([
            'add-to-workspace',
            'duplicate',
            'delete',
        ]);
    });

    /**
     * A copy from the list of a workspace belongs in this workspace, which the content system cannot store yet, so
     * the list of a workspace offers no copy.
     *
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('offers no copy in the list of a workspace', async () => {
        const view = await mountWithItemMenu({ workspace: 'spring' });

        expect(view.actionsOf('old-campaign')).toEqual([
            'add-to-workspace',
            'delete',
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('lists the copy of an item and shows its details', async () => {
        const view = await mountWithItemMenu();

        await view.selectAction('product-detail', 'duplicate');

        expect(view.overviewService.copy).toHaveBeenCalledWith('product-detail');
        expect(view.listedNames()).toContain('Product Detail (Copy)');
        expect(view.route.query.selected).toBe('product-detail-copy');
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('@spec:ES-MANAGE-011 asks to confirm the delete of an unused page and then does not list it', async () => {
        const view = await mountWithItemMenu();

        await view.selectAction('old-campaign', 'delete');

        expect(view.wrapper.get('.modal-title').text()).toBe(
            'sw-experience-studio.overview.deleteModal.title {"name":"Old campaign"}',
        );
        expect(view.modalText('text').text()).toBe('sw-experience-studio.overview.deleteModal.text {"name":"Old campaign"}');

        await view.click(modal('confirm'));

        expect(view.overviewService.delete).toHaveBeenCalledWith('old-campaign', 0);
        expect(view.listedNames()).not.toContain('Old campaign');
        expect(view.wrapper.find('.modal').exists()).toBe(false);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('@spec:ES-MANAGE-039 tells about unpublished changes only when the item has them', async () => {
        const view = await mountWithItemMenu();

        await view.selectAction('black-week', 'delete');

        expect(view.modalText('unpublished-changes').text()).toBe(
            'sw-experience-studio.overview.deleteModal.unpublishedChanges {"name":"Black Week"}',
        );

        await view.click(modal('cancel'));
        await view.selectAction('old-campaign', 'delete');

        expect(view.modalText('text').exists()).toBe(true);
        expect(view.modalText('unpublished-changes').exists()).toBe(false);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('@spec:ES-MANAGE-013 keeps the template and its assignments when the merchant cancels the delete', async () => {
        const view = await mountWithItemMenu();

        await view.selectAction('product-detail-wide', 'delete');

        expect(view.modalText('assignments').text()).toBe(
            'sw-experience-studio.overview.deleteModal.useDefaultProducts {"name":"Product Detail Wide","count":68}',
        );

        await view.click(modal('cancel'));

        expect(view.overviewService.delete).not.toHaveBeenCalled();
        expect(view.wrapper.find('.modal').exists()).toBe(false);
        expect(view.listedNames()).toContain('Product Detail Wide');
        expect(
            view.wrapper
                .get('[data-item-id="product-detail-wide"]')
                .element.closest('tr')!
                .querySelector('[data-column="usage"]')!.textContent,
        ).toBe('sw-experience-studio.overview.usage.product {"count":68}');
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('@spec:ES-MANAGE-026 tells when no default template exists for the assigned products, and deletes the template', async () => {
        const view = await mountWithItemMenu({}, ALL_PRIVILEGES, [
            { ...productDetail, default: false },
            productDetailWide,
        ]);

        await view.selectAction('product-detail-wide', 'delete');

        expect(view.modalText('assignments').text()).toBe(
            'sw-experience-studio.overview.deleteModal.noDefaultProducts {"name":"Product Detail Wide","count":68}',
        );

        await view.click(modal('confirm'));

        expect(view.overviewService.delete).toHaveBeenCalledWith('product-detail-wide');
        expect(view.listedNames()).not.toContain('Product Detail Wide');
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('@spec:ES-MANAGE-012 deletes a used template after the merchant confirms, and the default stays', async () => {
        const view = await mountWithItemMenu();

        await view.selectAction('product-detail-wide', 'delete');

        expect(view.modalText('assignments').text()).toBe(
            'sw-experience-studio.overview.deleteModal.useDefaultProducts {"name":"Product Detail Wide","count":68}',
        );

        await view.click(modal('confirm'));

        expect(view.overviewService.delete).toHaveBeenCalledWith('product-detail-wide');
        expect(view.listedNames()).not.toContain('Product Detail Wide');
        expect(view.usageOf('product-detail')).toBe('sw-experience-studio.overview.usage.default');
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('@spec:ES-MANAGE-027 deletes a page only together with its landing pages, and keeps both when the merchant cancels', async () => {
        const summerSale = overviewItem({ name: 'Summer sale', assignedCount: 2 });
        const view = await mountWithItemMenu({}, ALL_PRIVILEGES, [summerSale]);

        await view.selectAction('summer-sale', 'delete');

        expect(view.modalText('landing-pages').text()).toBe(
            'sw-experience-studio.overview.deleteModal.landingPages {"name":"Summer sale","count":2}',
        );
        expect(view.wrapper.findAll('.modal button').map((button) => button.text())).toEqual([
            'global.default.cancel',
            'sw-experience-studio.overview.deleteModal.confirmWithLandingPages {"count":2}',
        ]);

        await view.click(modal('cancel'));

        expect(view.overviewService.delete).not.toHaveBeenCalled();
        expect(view.listedNames()).toEqual(['Summer sale']);

        await view.selectAction('summer-sale', 'delete');
        await view.click(modal('confirm'));

        expect(view.overviewService.delete).toHaveBeenCalledWith('summer-sale', 2);
        expect(view.listedNames()).toEqual([]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('@spec:ES-MANAGE-037 tells that a delete failed and still lists the item', async () => {
        const summerSale = overviewItem({ name: 'Summer sale', assignedCount: 2 });
        const view = await mountWithItemMenu({}, ALL_PRIVILEGES, [summerSale]);
        view.overviewService.delete.mockRejectedValueOnce({
            response: { status: 500, data: { errors: [{ code: 'FRAMEWORK__WRITE_ERROR' }] } },
        });

        await view.selectAction('summer-sale', 'delete');
        await view.click(modal('confirm'));

        expect(view.modalText('error').text()).toBe(
            'sw-experience-studio.overview.deleteModal.failed {"name":"Summer sale"}',
        );
        expect(view.listedNames()).toEqual(['Summer sale']);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('closes the details of a deleted item', async () => {
        const view = await mountWithItemMenu({ selected: 'old-campaign' });

        await view.selectAction('old-campaign', 'delete');
        await view.click(modal('confirm'));

        expect(view.route.query.selected).toBeUndefined();
        expect(view.listedNames()).not.toContain('Old campaign');
    });

    /**
     * Each item has the same actions in the grid, in the table and in its details.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('shows the actions of the roles of the merchant also in the menu of the details', async () => {
        const viewer = await mountWithItemMenu({ selected: 'black-week' }, ['experience_studio.viewer']);

        expect(viewer.details().exists()).toBe(true);
        expect(viewer.details().find('.sw-experience-studio-overview-item-menu').exists()).toBe(false);
        viewer.wrapper.unmount();
        jest.restoreAllMocks();

        const deleter = await mountWithItemMenu({ selected: 'black-week' }, [
            'experience_studio.viewer',
            'experience_studio.deleter',
        ]);

        expect(deleter.actionsInDetails()).toEqual(deleter.actionsOf('black-week'));
        expect(deleter.actionsInDetails()).toEqual(['delete']);
        deleter.wrapper.unmount();
        jest.restoreAllMocks();

        const everyone = await mountWithItemMenu({ selected: 'black-week' });

        expect(everyone.actionsInDetails()).toEqual(everyone.actionsOf('black-week'));
        expect(everyone.actionsInDetails()).toEqual([
            'add-to-workspace',
            'duplicate',
            'delete',
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('deletes the item with the menu of its details and closes them', async () => {
        const view = await mountWithItemMenu({ selected: 'old-campaign' });

        (view.details().find(menu('delete')).element as HTMLElement).click();
        await flushPromises();
        await view.click(modal('confirm'));

        expect(view.overviewService.delete).toHaveBeenCalledWith('old-campaign', 0);
        expect(view.route.query.selected).toBeUndefined();
        expect(view.details().exists()).toBe(false);
        expect(view.listedNames()).not.toContain('Old campaign');
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('shows the details of the copy after a copy with the menu of the details', async () => {
        const view = await mountWithItemMenu({ selected: 'black-week' });

        (view.details().find(menu('duplicate')).element as HTMLElement).click();
        await flushPromises();

        expect(view.details().text()).toContain('Black Week (Copy)');
        expect(view.listedNames()).toContain('Black Week (Copy)');
    });
});
