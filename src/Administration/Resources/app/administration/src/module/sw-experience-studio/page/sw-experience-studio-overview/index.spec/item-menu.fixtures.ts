import type { LocationQuery } from 'vue-router';
import type {
    ContentSystemLayoutOverviewItem,
    ContentSystemLayoutOverviewWorkspace,
} from 'src/core/service/api/content-system-layout-overview.api.service';
import { mountOverview, overviewItem, translateWithValues } from './overview-page.fixtures';

/** A workspace that the menu offers. */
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
/**
 * The default product template.
 *
 * @private
 * @sw-package discovery
 */
export const productDetail = overviewItem({ name: 'Product Detail', kind: 'product', usage: 180, default: true });
/**
 * A product template that 68 products use.
 *
 * @private
 * @sw-package discovery
 */
export const productDetailWide = overviewItem({
    name: 'Product Detail Wide',
    kind: 'product',
    usage: 68,
    assignedCount: 68,
});

/**
 * The privileges of a merchant with all roles of the Experience Studio.
 *
 * @private
 * @sw-package discovery
 */
export const ALL_PRIVILEGES = [
    'experience_studio.viewer',
    'experience_studio.editor',
    'experience_studio.creator',
    'experience_studio.deleter',
];

/**
 * The selector of an element of the item menu.
 *
 * @private
 * @sw-package discovery
 */
export const menu = (element: string) => `.sw-experience-studio-overview-item-menu__${element}`;
/**
 * The selector of an element of the delete dialog.
 *
 * @private
 * @sw-package discovery
 */
export const modal = (element: string) => `.sw-experience-studio-overview-delete-modal__${element}`;

/**
 * Mounts the Overview with the menu of each item and its delete dialog; the server copies and deletes the items.
 *
 * @private
 * @sw-package discovery
 */
export async function mountWithItemMenu(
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
