/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import 'src/module/sw-experience-studio/store/experience-studio-workspace.store';
import type {
    ContentSystemLayoutOverviewItem,
    ContentSystemLayoutOverviewWorkspace,
} from 'src/core/service/api/content-system-layout-overview.api.service';

function item(overrides: Partial<ContentSystemLayoutOverviewItem> = {}): ContentSystemLayoutOverviewItem {
    return {
        id: 'summer-sale',
        name: 'Summer sale',
        kind: 'landing_page',
        status: 'published',
        lastEditedAt: '2026-12-01T10:00:00.000+00:00',
        createdAt: '2026-11-01T09:00:00.000+00:00',
        usage: null,
        assignedCount: 1,
        keptLandingPageCount: 0,
        unused: false,
        default: false,
        defaultSalesChannels: [],
        workspaces: [],
        labelIds: [],
        ...overrides,
    };
}

function workspace(id: string, name: string): ContentSystemLayoutOverviewWorkspace {
    return { id, name, itemCount: 0, createdAt: '2026-11-20T09:00:00.000+00:00', createdBy: null };
}

const spring = workspace('spring', 'Spring collection 2027');
const hero = workspace('hero', 'Hero ideas');

const SNIPPETS = 'sw-experience-studio.overview.itemMenu';
const css = (element: string) => `.sw-experience-studio-overview-item-menu__${element}`;
const slotStub = { template: '<div><slot /></div>' };
/** Whether the menu stayed open after a select. */
const selectPrevented = jest.fn();

function serverError(status: number, code: string) {
    return { response: { status, data: { errors: [{ code }] } } };
}

const ALL_ACTIONS = { allowAddToWorkspace: true, allowCopy: true, allowDelete: true };

async function createWrapper(props: Record<string, unknown> = {}) {
    const overviewService = {
        copy: jest.fn(() =>
            Promise.resolve({ id: 'summer-sale-copy', name: 'Summer sale (Copy)', originalHasUnpublishedChanges: false }),
        ),
    };
    jest.spyOn(Shopware, 'Service').mockImplementation(((name: string) => {
        return { contentSystemLayoutOverviewService: overviewService }[name];
    }) as never);
    const notify = jest.spyOn(Shopware.Store.get('notification'), 'createNotification').mockReturnValue(null);
    const store = Shopware.Store.get('experienceStudioWorkspace');
    const addLayouts = jest.spyOn(store, 'addLayouts').mockResolvedValue(['summer-sale']);

    const wrapper = mount(await wrapTestComponent('sw-experience-studio-overview-item-menu', { sync: true }), {
        props: { item: item(), workspaces: [spring, hero], ...ALL_ACTIONS, ...props },
        global: {
            mocks: {
                $t: (key: string, values?: Record<string, unknown>) => (values ? `${key} ${JSON.stringify(values)}` : key),
            },
            stubs: {
                'mt-dropdown-menu-root': slotStub,
                'mt-dropdown-menu-trigger': slotStub,
                'mt-dropdown-menu-portal': slotStub,
                'mt-dropdown-menu-sub': slotStub,
                'mt-action-menu': slotStub,
                'mt-action-menu-group': slotStub,
                'mt-action-menu-item': {
                    props: ['disabled'],
                    emits: ['select'],
                    template:
                        '<button type="button" :disabled="disabled" @click="$emit(\'select\', { preventDefault: selectPrevented })"><slot /></button>',
                    setup: () => ({ selectPrevented }),
                },
                'mt-icon': true,
                'sw-experience-studio-overview-workspace-modal': {
                    props: ['layoutIds'],
                    emits: ['created'],
                    template:
                        '<button class="workspace-modal-stub" :data-layout-ids="layoutIds.join(\',\')" @click="$emit(\'created\', \'service\')"></button>',
                },
                'sw-experience-studio-overview-delete-modal': {
                    props: ['item', 'defaultExists'],
                    emits: ['deleted', 'items-changed'],
                    template: `<div class="delete-modal-stub" :data-default-exists="String(defaultExists)">
                        <button class="delete-modal-confirm" @click="$emit('deleted', item.id)"></button>
                    </div>`,
                },
            },
        },
    });

    const click = async (selector: string): Promise<void> => {
        await wrapper.get(selector).trigger('click');
        await flushPromises();
    };

    return {
        wrapper,
        overviewService,
        notify,
        addLayouts,
        click,
        has: (element: string) => wrapper.find(css(element)).exists(),
        messages: () => notify.mock.calls.map(([notification]) => `${notification.variant}: ${notification.message}`),
    };
}

/**
 * The menu of an item in the table of the Overview, see rules R1, R4, R9, R11 and R12 of
 * specs/content/experience-studio/layout-management.md and rule R6 of
 * specs/content/experience-studio/layout-workspaces.md.
 */
describe('src/module/sw-experience-studio/component/sw-experience-studio-overview-item-menu', () => {
    afterEach(() => {
        jest.restoreAllMocks();
        selectPrevented.mockClear();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('names the item in the label of its menu button', async () => {
        const view = await createWrapper();

        expect(view.wrapper.get(css('trigger')).attributes('aria-label')).toBe(`${SNIPPETS}.label {"name":"Summer sale"}`);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it.each([
        ['allowAddToWorkspace', 'add-to-workspace'],
        ['allowCopy', 'duplicate'],
        ['allowDelete', 'delete'],
    ])('shows an action only with its permission: %s', async (permission, element) => {
        const view = await createWrapper({
            allowAddToWorkspace: false,
            allowCopy: false,
            allowDelete: false,
            [permission]: true,
        });

        expect(['add-to-workspace', 'duplicate', 'delete'].filter((action) => view.has(action))).toEqual([element]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('@spec:ES-MANAGE-014 shows delete for the default template, but the merchant cannot use it, with the reason in a tooltip', async () => {
        const view = await createWrapper({ item: item({ name: 'Product Detail', kind: 'product', default: true }) });
        const deleteItem = view.wrapper.get(css('delete'));

        // The menu skips a disabled item with the arrow keys, so the delete is only marked as disabled: a keyboard
        // user reaches it, and a screen reader reads the reason with it, because the tooltip shows only on hover.
        expect(deleteItem.attributes('disabled')).toBeUndefined();
        expect(deleteItem.attributes('aria-disabled')).toBe('true');
        expect(deleteItem.attributes('tooltip-mock-message')).toBe(`${SNIPPETS}.deleteDefault`);
        expect(deleteItem.attributes('tooltip-mock-disabled')).toBe('false');
        expect(deleteItem.get('.visually-hidden').text()).toBe(`${SNIPPETS}.deleteDefault`);

        await view.click(css('delete'));

        // The menu stays open, and nothing happens.
        expect(selectPrevented).toHaveBeenCalledTimes(1);
        expect(view.wrapper.find('.delete-modal-stub').exists()).toBe(false);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('@spec:ES-MANAGE-042 names the sales channel in which the template is the default when the merchant cannot delete it', async () => {
        const view = await createWrapper({
            item: item({
                name: 'Product Detail B2B',
                kind: 'product',
                defaultSalesChannels: [{ id: 'b2b', name: 'Madame Pinsel B2B' }],
            }),
        });

        expect(view.wrapper.get(css('delete')).attributes('aria-disabled')).toBe('true');
        expect(view.wrapper.get(css('delete')).attributes('tooltip-mock-message')).toBe(
            `${SNIPPETS}.deleteDefaultInSalesChannels {"salesChannels":"Madame Pinsel B2B"}`,
        );
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('keeps the delete of a sales channel default blocked without naming a sales channel that the user may not read', async () => {
        const view = await createWrapper({
            item: item({
                name: 'Product Detail B2B',
                kind: 'product',
                defaultSalesChannels: [{ id: 'b2b', name: null }],
            }),
        });

        expect(view.wrapper.get(css('delete')).attributes('aria-disabled')).toBe('true');
        expect(view.wrapper.get(css('delete')).attributes('tooltip-mock-message')).toBe(
            `${SNIPPETS}.deleteDefaultInHiddenSalesChannels`,
        );
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('opens the delete modal with the default of the kind, and emits the deleted item', async () => {
        const view = await createWrapper({ defaultExists: true });

        expect(view.wrapper.get(css('delete')).attributes('tooltip-mock-disabled')).toBe('true');
        expect(view.wrapper.get(css('delete')).attributes('aria-disabled')).toBeUndefined();
        expect(view.wrapper.find(`${css('delete')} .visually-hidden`).exists()).toBe(false);

        await view.click(css('delete'));

        expect(view.wrapper.get('.delete-modal-stub').attributes('data-default-exists')).toBe('true');

        await view.click('.delete-modal-confirm');

        expect(view.wrapper.emitted('deleted')).toEqual([['summer-sale']]);
        expect(view.wrapper.find('.delete-modal-stub').exists()).toBe(false);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('tells that it added the copy of a page, which has no landing page, and emits the copy @spec:ES-MANAGE-044', async () => {
        const view = await createWrapper();

        await view.click(css('duplicate'));

        expect(view.overviewService.copy).toHaveBeenCalledWith('summer-sale');
        expect(view.messages()).toEqual([
            `success: ${SNIPPETS}.copied {"name":"Summer sale (Copy)"} ${SNIPPETS}.copiedWithoutLandingPage`,
        ]);
        expect(view.wrapper.emitted('copied')).toEqual([['summer-sale-copy']]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('tells that the copy does not have the unpublished changes of the original', async () => {
        const view = await createWrapper({ item: item({ id: 'product-detail', name: 'Product Detail', kind: 'product' }) });
        view.overviewService.copy.mockResolvedValueOnce({
            id: 'product-detail-copy',
            name: 'Product Detail (Copy)',
            originalHasUnpublishedChanges: true,
        });

        await view.click(css('duplicate'));

        expect(view.messages()).toEqual([
            `success: ${SNIPPETS}.copied {"name":"Product Detail (Copy)"} ${SNIPPETS}.copiedWithoutChanges {"name":"Product Detail"}`,
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it.each([
        [
            'a different user deleted the item',
            404,
            'CONTENT_SYSTEM__CONTENT_LAYOUT_NOT_FOUND',
            'notFound',
            'warning',
            1,
        ],
        [
            'the copy fails',
            500,
            'FRAMEWORK__WRITE_ERROR',
            'copyFailed',
            'error',
            undefined,
        ],
    ])('tells which item it could not copy when %s', async (_, status, code, snippet, level, itemsChanged) => {
        const view = await createWrapper();
        view.overviewService.copy.mockRejectedValueOnce(serverError(status, code));

        await view.click(css('duplicate'));

        expect(view.messages()).toEqual([`${level}: ${SNIPPETS}.${snippet} {"name":"Summer sale"}`]);
        expect(view.wrapper.emitted('copied')).toBeUndefined();
        expect(view.wrapper.emitted('items-changed')?.length).toBe(itemsChanged);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('adds the item to a workspace, tells it, and emits the workspace', async () => {
        const view = await createWrapper();

        await view.click(`${css('workspace')}[data-workspace="hero"]`);

        expect(view.addLayouts).toHaveBeenCalledWith('hero', ['summer-sale']);
        expect(view.messages()).toEqual([
            `success: ${SNIPPETS}.addedToWorkspace {"name":"Summer sale","workspace":"Hero ideas"}`,
        ]);
        expect(view.wrapper.emitted('workspace-changed')).toEqual([['hero']]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('adds nothing and says so when the workspace has the item already', async () => {
        const view = await createWrapper();
        view.addLayouts.mockResolvedValueOnce([]);

        await view.click(`${css('workspace')}[data-workspace="spring"]`);

        expect(view.messages()).toEqual([
            'info: sw-experience-studio.overview.bulk.alreadyInWorkspace {"name":"Summer sale","workspace":"Spring collection 2027"}',
        ]);
        expect(view.wrapper.emitted('workspace-changed')).toBeUndefined();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('tells which item it could not add, and shows the current list', async () => {
        const view = await createWrapper();
        view.addLayouts.mockRejectedValueOnce(new Error('The workspace was deleted.'));

        await view.click(`${css('workspace')}[data-workspace="spring"]`);

        expect(view.messages()).toEqual([
            `error: ${SNIPPETS}.addToWorkspaceFailed {"name":"Summer sale","workspace":"Spring collection 2027"}`,
        ]);
        expect(view.wrapper.emitted('items-changed')).toHaveLength(1);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('creates a new workspace with the item and emits it', async () => {
        const view = await createWrapper();

        await view.click(css('new-workspace'));

        expect(view.wrapper.get('.workspace-modal-stub').attributes('data-layout-ids')).toBe('summer-sale');

        await view.click('.workspace-modal-stub');

        expect(view.wrapper.emitted('workspace-changed')).toEqual([['service']]);
        expect(view.wrapper.find('.workspace-modal-stub').exists()).toBe(false);
    });
});
