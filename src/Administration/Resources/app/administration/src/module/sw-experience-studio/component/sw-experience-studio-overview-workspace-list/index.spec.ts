import { mount } from '@vue/test-utils';
import type { ContentSystemLayoutOverviewWorkspace } from 'src/core/service/api/content-system-layout-overview.api.service';
import 'src/module/sw-experience-studio/store/experience-studio-workspace.store';
import type { ExperienceStudioWorkspaceStore } from 'src/module/sw-experience-studio/store/experience-studio-workspace.store';

function workspace(name: string, itemCount: number): ContentSystemLayoutOverviewWorkspace {
    return { id: name, name, itemCount, createdAt: '2026-11-20T08:00:00.000+00:00', createdBy: null };
}

const group = (element: string) => `.sw-experience-studio-overview-nav-group__${element}`;

const modal = (element: string) => `.sw-experience-studio-overview-confirm-delete-modal__${element}`;

const slotStub = { template: '<div><slot /></div>' };

function workspaceStore(): ExperienceStudioWorkspaceStore {
    return Shopware.Store.get('experienceStudioWorkspace');
}

async function createWrapper(
    workspaces: ContentSystemLayoutOverviewWorkspace[],
    activeWorkspaceId: string | null = null,
    allowCreate = false,
    { allowRename = false, allowDelete = false } = {},
) {
    const wrapper = mount(await wrapTestComponent('sw-experience-studio-overview-workspace-list', { sync: true }), {
        props: { workspaces, activeWorkspaceId, allowCreate, allowRename, allowDelete },
        global: {
            stubs: {
                'sw-experience-studio-overview-nav-group': await wrapTestComponent(
                    'sw-experience-studio-overview-nav-group',
                    { sync: true },
                ),
                'sw-experience-studio-overview-confirm-delete-modal': await wrapTestComponent(
                    'sw-experience-studio-overview-confirm-delete-modal',
                    { sync: true },
                ),
                'mt-icon': true,
                'mt-dropdown-menu-root': slotStub,
                'mt-dropdown-menu-trigger': slotStub,
                'mt-dropdown-menu-portal': slotStub,
                'mt-action-menu': slotStub,
                'mt-action-menu-item': {
                    emits: ['select'],
                    template: '<button type="button" @click="$emit(\'select\')"><slot /></button>',
                },
                'mt-modal-root': slotStub,
                'mt-modal': {
                    props: ['title'],
                    template: '<div><h2 class="modal-title">{{ title }}</h2><slot /><slot name="footer" /></div>',
                },
                'mt-text': { template: '<p><slot /></p>' },
                'mt-banner': { template: '<p><slot /></p>' },
                'mt-button': { template: '<button type="button"><slot /></button>' },
                'sw-experience-studio-overview-workspace-modal': {
                    props: ['workspace'],
                    emits: ['renamed'],
                    template:
                        '<button class="workspace-modal-stub" :data-name="workspace?.name" @click="$emit(\'renamed\', workspace.id)"></button>',
                },
            },
        },
    });

    const rows = () => wrapper.findAll(group('row'));
    const chooseAction = async (action: 'rename' | 'delete', row: number): Promise<void> => {
        await wrapper.findAll(`[data-workspace-action="${action}"]`)[row].trigger('click');
    };

    return { wrapper, rows, chooseAction };
}

/**
 * The workspaces in the left panel of the Overview, see rules R1 and R5 of
 * specs/content/experience-studio/layout-workspaces.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-overview-workspace-list', () => {
    beforeEach(() => {
        localStorage.clear();
        Shopware.Store.get('session').currentUser = { id: 'user-anna' } as Entity<'user'>;
    });

    afterEach(() => {
        Shopware.Store.get('session').currentUser = null;
        jest.restoreAllMocks();
    });

    /** @behavior */
    it('lists all workspaces with their names and the numbers of their items', async () => {
        const { wrapper, rows } = await createWrapper([
            workspace('Autumn 2026', 0),
            workspace('Hero ideas', 1),
            workspace('Spring collection 2027', 4),
        ]);

        expect(wrapper.get('h3').text()).toBe('sw-experience-studio.overview.workspace.title');
        expect(rows().map((row) => row.get(group('name')).text())).toEqual([
            'Autumn 2026',
            'Hero ideas',
            'Spring collection 2027',
        ]);
        expect(rows().map((row) => row.get(group('count')).text())).toEqual([
            '0',
            '1',
            '4',
        ]);
    });

    /** @behavior */
    it('shows nothing to a user who cannot create a workspace while no workspace exists', async () => {
        const { wrapper } = await createWrapper([]);

        expect(wrapper.find('.sw-experience-studio-overview-workspace-list').exists()).toBe(false);
    });

    /**
     * The first workspace had no way in: the section with the action that creates one was hidden.
     * @behavior
     */
    it('offers to create the first workspace while no workspace exists', async () => {
        const { wrapper, rows } = await createWrapper([], null, true);

        expect(wrapper.get('h3').text()).toBe('sw-experience-studio.overview.workspace.title');
        expect(wrapper.find(group('toggle')).exists()).toBe(false);
        expect(rows()).toHaveLength(0);
        expect(wrapper.find('.workspace-modal-stub').exists()).toBe(false);

        await wrapper.get(group('create')).trigger('click');

        expect(wrapper.find('.workspace-modal-stub').exists()).toBe(true);
    });

    /** @behavior */
    it('tells which workspace the merchant selects', async () => {
        const { wrapper } = await createWrapper([
            workspace('Hero ideas', 1),
            workspace('Spring collection 2027', 4),
        ]);

        await wrapper.get('[data-nav-item="Spring collection 2027"]').trigger('click');

        expect(wrapper.emitted('select')).toEqual([['Spring collection 2027']]);
    });

    /** @characterization */
    it('marks the workspace whose list the Overview shows', async () => {
        const { wrapper, rows } = await createWrapper(
            [
                workspace('Hero ideas', 1),
                workspace('Spring collection 2027', 4),
            ],
            'Hero ideas',
        );

        expect(wrapper.findAll(group('item')).map((row) => row.classes('is--active'))).toEqual([
            true,
            false,
        ]);
        expect(rows().map((row) => row.attributes('aria-current'))).toEqual([
            'page',
            undefined,
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('offers the rename to a user who can change workspaces and the delete to one who can delete them', async () => {
        const getActions = async (permissions: { allowRename?: boolean; allowDelete?: boolean }) => {
            const { wrapper } = await createWrapper([workspace('Hero ideas', 1)], null, false, permissions);

            return {
                menu: wrapper.find(group('menu')).exists(),
                actions: wrapper
                    .findAll('[data-workspace-action]')
                    .map((action) => action.attributes('data-workspace-action')),
            };
        };

        expect(await getActions({})).toEqual({ menu: false, actions: [] });
        expect(await getActions({ allowRename: true })).toEqual({ menu: true, actions: ['rename'] });
        expect(await getActions({ allowDelete: true })).toEqual({ menu: true, actions: ['delete'] });
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('renames a workspace in the dialog and tells the Overview', async () => {
        const { wrapper, chooseAction } = await createWrapper(
            [
                workspace('Hero ideas', 1),
                workspace('Spring collection 2027', 4),
            ],
            null,
            false,
            { allowRename: true },
        );

        expect(wrapper.find('.workspace-modal-stub').exists()).toBe(false);

        await chooseAction('rename', 0);

        expect(wrapper.get('.workspace-modal-stub').attributes('data-name')).toBe('Hero ideas');

        await wrapper.get('.workspace-modal-stub').trigger('click');

        expect(wrapper.emitted('renamed')).toEqual([['Hero ideas']]);
        expect(wrapper.find('.workspace-modal-stub').exists()).toBe(false);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('deletes a workspace only after the merchant confirms, and tells the Overview', async () => {
        const remove = jest.spyOn(workspaceStore(), 'remove').mockResolvedValue();
        const { wrapper, chooseAction } = await createWrapper(
            [
                workspace('Hero ideas', 1),
                workspace('Spring collection 2027', 4),
            ],
            null,
            false,
            { allowDelete: true },
        );
        const confirm = () => wrapper.find(modal('confirm'));

        await chooseAction('delete', 1);

        expect(wrapper.get('.modal-title').text()).toBe('sw-experience-studio.overview.workspace.delete.title');
        expect(wrapper.get('.sw-experience-studio-overview-confirm-delete-modal').text()).toContain(
            'sw-experience-studio.overview.workspace.delete.text',
        );

        await wrapper.get(modal('cancel')).trigger('click');

        expect(confirm().exists()).toBe(false);
        expect(remove).not.toHaveBeenCalled();

        await chooseAction('delete', 1);
        await confirm().trigger('click');
        await flushPromises();

        expect(remove).toHaveBeenCalledWith('Spring collection 2027');
        expect(wrapper.emitted('deleted')).toEqual([['Spring collection 2027']]);
        expect(confirm().exists()).toBe(false);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('keeps the confirmation open and tells the merchant when the workspace could not be deleted', async () => {
        jest.spyOn(workspaceStore(), 'remove').mockRejectedValue(new Error('failed'));
        const { wrapper, chooseAction } = await createWrapper([workspace('Hero ideas', 1)], null, false, {
            allowDelete: true,
        });

        await chooseAction('delete', 0);
        await wrapper.get(modal('confirm')).trigger('click');
        await flushPromises();

        expect(wrapper.get(modal('error')).text()).toBe('sw-experience-studio.overview.workspace.delete.failed');
        expect(wrapper.find(modal('confirm')).exists()).toBe(true);
        expect(wrapper.emitted('deleted')).toBeUndefined();
    });
});
