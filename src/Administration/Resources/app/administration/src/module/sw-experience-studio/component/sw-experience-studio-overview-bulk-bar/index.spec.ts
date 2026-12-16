/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import 'src/module/sw-experience-studio/store/experience-studio-workspace.store';
import type {
    ContentSystemLayoutOverviewItem,
    ContentSystemLayoutOverviewWorkspace,
} from 'src/core/service/api/content-system-layout-overview.api.service';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';

function item(name: string): ContentSystemLayoutOverviewItem {
    return {
        id: name.toLowerCase().replace(/\s+/g, '-'),
        name,
        kind: 'landing_page',
        status: 'published',
        lastEditedAt: '2026-12-01T10:00:00.000+00:00',
        createdAt: '2026-11-01T09:00:00.000+00:00',
        usage: null,
        assignedCount: 0,
        keptLandingPageCount: 0,
        unused: false,
        default: false,
        defaultSalesChannels: [],
        workspaces: [],
        labelIds: [],
    };
}

const colourFamily = item('Colour family');
const inspiration = item('Inspiration');

const legal: ContentSystemLayoutLabel = { id: 'legal', name: 'Legal', color: 'teal', itemCount: 0 };

function workspace(id: string, name: string): ContentSystemLayoutOverviewWorkspace {
    return { id, name, itemCount: 0, createdAt: '2026-11-20T09:00:00.000+00:00', createdBy: null };
}

const spring = workspace('spring', 'Spring collection 2027');
const wallpaper = workspace('wallpaper', 'Wallpaper collab launch');

const css = (element: string) => `.sw-experience-studio-overview-bulk-bar__${element}`;
const slotStub = { template: '<div><slot /></div>' };

async function createWrapper(items = [colourFamily, inspiration]) {
    const labelService = {
        assign: jest.fn(() => Promise.resolve({})),
        unassign: jest.fn(() => Promise.resolve({})),
    };
    jest.spyOn(Shopware, 'Service').mockImplementation(((name: string) => {
        return { contentSystemLayoutLabelService: labelService }[name];
    }) as never);
    const notify = jest.spyOn(Shopware.Store.get('notification'), 'createNotification').mockReturnValue(null);
    const store = Shopware.Store.get('experienceStudioWorkspace');
    const addLayouts = jest.spyOn(store, 'addLayouts');

    const wrapper = mount(await wrapTestComponent('sw-experience-studio-overview-bulk-bar', { sync: true }), {
        props: { items, labels: [legal], workspaces: [spring, wallpaper] },
        global: {
            mocks: {
                $t: (key: string, values?: Record<string, unknown>) => (values ? `${key} ${JSON.stringify(values)}` : key),
            },
            stubs: {
                'mt-dropdown-menu-root': slotStub,
                'mt-dropdown-menu-trigger': slotStub,
                'mt-dropdown-menu-portal': slotStub,
                'mt-action-menu': slotStub,
                'mt-action-menu-group': slotStub,
                'mt-action-menu-item': {
                    emits: ['select'],
                    template: '<button type="button" @click="$emit(\'select\', { preventDefault() {} })"><slot /></button>',
                },
                'mt-icon': true,
                'sw-experience-studio-overview-label-menu': {
                    props: ['labels', 'items'],
                    emits: ['assign', 'unassign', 'create'],
                    computed: {
                        layoutIds(): string[] {
                            return (this as unknown as { items: { id: string }[] }).items.map((selected) => selected.id);
                        },
                    },
                    template: `<div class="label-menu-stub" :data-layout-ids="layoutIds.join(',')">
                        <button class="assign-stub" @click="$emit('assign', 'legal', layoutIds)"></button>
                        <button class="unassign-stub" @click="$emit('unassign', 'legal', layoutIds)"></button>
                        <button class="create-stub" @click="$emit('create', { name: 'Summer', color: 'pink' }, layoutIds)"></button>
                    </div>`,
                },
                'sw-experience-studio-overview-workspace-modal': {
                    props: ['layoutIds'],
                    emits: ['created'],
                    template:
                        '<button class="workspace-modal-stub" :data-layout-ids="layoutIds.join(\',\')" @click="$emit(\'created\', \'service\')"></button>',
                },
            },
        },
    });

    const click = async (selector: string): Promise<void> => {
        await wrapper.get(selector).trigger('click');
        await flushPromises();
    };
    const notifications = () =>
        notify.mock.calls.map(([notification]) => ({ variant: notification.variant, message: notification.message }));

    return { wrapper, labelService, addLayouts, click, notifications };
}

/**
 * The actions on the items that the merchant selected in the table of the Overview, see rule R15 of
 * specs/content/experience-studio/layout-management.md and rule R6 of
 * specs/content/experience-studio/layout-workspaces.md.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-overview-bulk-bar', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('shows how many items are selected and clears the selection on request @spec:ES-MANAGE-020', async () => {
        const view = await createWrapper();

        expect(view.wrapper.get(css('count')).text()).toBe('sw-experience-studio.overview.bulk.count {"count":2}');
        expect(view.wrapper.get('.label-menu-stub').attributes('data-layout-ids')).toBe('colour-family,inspiration');

        await view.click(css('deselect'));

        expect(view.wrapper.emitted('deselect')).toHaveLength(1);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('adds a label to all selected items and tells how many got it', async () => {
        const view = await createWrapper();
        view.labelService.assign.mockResolvedValueOnce({
            label: { id: 'legal', name: 'Legal', color: 'teal' },
            created: false,
            assigned: 2,
            notAssigned: 0,
            notAssignedLayoutIds: [],
        });

        await view.click('.assign-stub');

        expect(view.labelService.assign).toHaveBeenCalledWith({
            layoutIds: [
                'colour-family',
                'inspiration',
            ],
            labelId: 'legal',
        });
        expect(view.notifications()).toEqual([
            { variant: 'success', message: 'sw-experience-studio.overview.bulk.labelAdded {"name":"Legal","count":2}' },
        ]);
        expect(view.wrapper.emitted('item-labels-changed')).toEqual([
            [
                {
                    labelId: 'legal',
                    layoutIds: [
                        'colour-family',
                        'inspiration',
                    ],
                    hasLabel: true,
                },
            ],
        ]);
        expect(view.wrapper.emitted('labels-changed')).toHaveLength(1);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('tells how many items got the label and how many did not, and has the list loaded again', async () => {
        const view = await createWrapper();
        view.labelService.assign.mockResolvedValueOnce({
            label: { id: 'legal', name: 'Legal', color: 'teal' },
            created: false,
            assigned: 1,
            notAssigned: 1,
            notAssignedLayoutIds: ['inspiration'],
        });

        await view.click('.assign-stub');

        expect(view.notifications()).toEqual([
            {
                variant: 'warning',
                message:
                    'sw-experience-studio.overview.bulk.labelAdded {"name":"Legal","count":1} sw-experience-studio.overview.bulk.labelNotAdded {"count":1}',
            },
        ]);
        expect(view.wrapper.emitted('item-labels-changed')).toEqual([
            [{ labelId: 'legal', layoutIds: ['colour-family'], hasLabel: true }],
        ]);
        expect(view.wrapper.emitted('items-changed')).toEqual([[['inspiration']]]);
        expect(view.wrapper.emitted('labels-changed')).toBeUndefined();
    });

    /**
     * The Overview removes the items that do not exist any more from the selection, so a following action does not
     * fail for them again.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('removes a label and hands on the items that do not exist any more', async () => {
        const view = await createWrapper();
        view.labelService.unassign.mockResolvedValueOnce({
            unassigned: 1,
            notUnassigned: 1,
            notUnassignedLayoutIds: ['colour-family'],
        });

        await view.click('.unassign-stub');

        expect(view.notifications()).toEqual([
            {
                variant: 'warning',
                message:
                    'sw-experience-studio.overview.bulk.labelRemoved {"name":"Legal","count":1} sw-experience-studio.overview.bulk.itemsMissing {"count":1}',
            },
        ]);
        expect(view.wrapper.emitted('item-labels-changed')).toEqual([
            [{ labelId: 'legal', layoutIds: ['inspiration'], hasLabel: false }],
        ]);
        expect(view.wrapper.emitted('items-changed')).toEqual([[['colour-family']]]);
        expect(view.wrapper.emitted('labels-changed')).toBeUndefined();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('creates a label for the selected items and removes a label from them', async () => {
        const view = await createWrapper();
        view.labelService.assign.mockResolvedValueOnce({
            label: { id: 'summer', name: 'Summer', color: 'pink' },
            created: true,
            assigned: 2,
            notAssigned: 0,
            notAssignedLayoutIds: [],
        });
        view.labelService.unassign.mockResolvedValueOnce({ unassigned: 2, notUnassigned: 0, notUnassignedLayoutIds: [] });

        await view.click('.create-stub');
        await view.click('.unassign-stub');

        expect(view.labelService.assign).toHaveBeenCalledWith({
            layoutIds: [
                'colour-family',
                'inspiration',
            ],
            label: { name: 'Summer', color: 'pink' },
        });
        expect(view.labelService.unassign).toHaveBeenCalledWith('legal', [
            'colour-family',
            'inspiration',
        ]);
        expect(view.notifications()).toEqual([
            { variant: 'success', message: 'sw-experience-studio.overview.bulk.labelAdded {"name":"Summer","count":2}' },
            { variant: 'success', message: 'sw-experience-studio.overview.bulk.labelRemoved {"name":"Legal","count":2}' },
        ]);
        expect(view.wrapper.emitted('item-labels-changed')).toEqual([
            [
                {
                    labelId: 'summer',
                    layoutIds: [
                        'colour-family',
                        'inspiration',
                    ],
                    hasLabel: true,
                },
            ],
            [
                {
                    labelId: 'legal',
                    layoutIds: [
                        'colour-family',
                        'inspiration',
                    ],
                    hasLabel: false,
                },
            ],
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('tells the merchant when the labels could not be changed, and has the labels loaded again', async () => {
        const view = await createWrapper();
        view.labelService.assign.mockRejectedValueOnce(new Error('failed'));

        await view.click('.assign-stub');

        expect(view.notifications()).toEqual([
            { variant: 'error', message: 'sw-experience-studio.overview.label.changeFailed' },
        ]);
        expect(view.wrapper.emitted('item-labels-changed')).toBeUndefined();
        expect(view.wrapper.emitted('labels-changed')).toHaveLength(1);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('offers each workspace and a new workspace for the selected items', async () => {
        const view = await createWrapper();

        expect(view.wrapper.findAll(css('workspace')).map((entry) => entry.text())).toEqual([
            'Spring collection 2027',
            'Wallpaper collab launch',
        ]);
        expect(view.wrapper.get(css('new-workspace')).text()).toBe(
            'sw-experience-studio.overview.bulk.newWorkspace {"count":2}',
        );
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('adds the selected items to a workspace and names the item that the workspace has already', async () => {
        const view = await createWrapper();
        view.addLayouts.mockResolvedValueOnce(['inspiration']);

        await view.click(`${css('workspace')}[data-workspace="spring"]`);

        expect(view.addLayouts).toHaveBeenCalledWith('spring', [
            'colour-family',
            'inspiration',
        ]);
        expect(view.notifications()).toEqual([
            {
                variant: 'success',
                message:
                    'sw-experience-studio.overview.bulk.addedToWorkspace {"workspace":"Spring collection 2027","count":1}',
            },
            {
                variant: 'info',
                message:
                    'sw-experience-studio.overview.bulk.alreadyInWorkspace {"workspace":"Spring collection 2027","name":"Colour family"}',
            },
        ]);
        expect(view.wrapper.emitted('workspace-changed')).toEqual([['spring']]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('adds nothing to a workspace that has all selected items already, and says so', async () => {
        const view = await createWrapper();
        view.addLayouts.mockResolvedValueOnce([]);

        await view.click(`${css('workspace')}[data-workspace="spring"]`);

        expect(view.notifications()).toEqual([
            {
                variant: 'info',
                message:
                    'sw-experience-studio.overview.bulk.alreadyInWorkspaceCount {"workspace":"Spring collection 2027","count":2}',
            },
        ]);
        expect(view.wrapper.emitted('workspace-changed')).toBeUndefined();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('tells the merchant when the items could not be added to a workspace, and has the list loaded again', async () => {
        const view = await createWrapper();
        view.addLayouts.mockRejectedValueOnce(new Error('failed'));

        await view.click(`${css('workspace')}[data-workspace="wallpaper"]`);

        expect(view.notifications()).toEqual([
            {
                variant: 'error',
                message: 'sw-experience-studio.overview.bulk.addToWorkspaceFailed {"workspace":"Wallpaper collab launch"}',
            },
        ]);
        expect(view.wrapper.emitted('items-changed')).toHaveLength(1);
        expect(view.wrapper.emitted('workspace-changed')).toBeUndefined();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('creates a new workspace with the selected items and hands it on', async () => {
        const view = await createWrapper();

        expect(view.wrapper.find('.workspace-modal-stub').exists()).toBe(false);

        await view.click(css('new-workspace'));

        expect(view.wrapper.get('.workspace-modal-stub').attributes('data-layout-ids')).toBe('colour-family,inspiration');

        await view.click('.workspace-modal-stub');

        expect(view.wrapper.emitted('workspace-changed')).toEqual([['service']]);
        expect(view.wrapper.find('.workspace-modal-stub').exists()).toBe(false);
    });
});
