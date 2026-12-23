/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import '../../store/experience-studio-workspace.store';
import type { ExperienceStudioWorkspaceStore } from '../../store/experience-studio-workspace.store';
import type { ContentWorkspace } from '../../types/workspace.types';
import { addLayoutFrames, createWorkspaceConfiguration } from '../../util/workspace-configuration.util';

function workspace(id: string, name: string, layoutIds: string[] = []): ContentWorkspace {
    return {
        id,
        name,
        configuration: addLayoutFrames(createWorkspaceConfiguration(), layoutIds).configuration,
    } as ContentWorkspace;
}

describe('module/sw-experience-studio/component/sw-experience-studio-workspace-list', () => {
    let wrapper: Awaited<ReturnType<typeof createWrapper>>;
    let store: ExperienceStudioWorkspaceStore;
    let loadWorkspaces: jest.SpyInstance;
    let allowedRoles: string[];

    async function createWrapper() {
        const list = mount(await wrapTestComponent('sw-experience-studio-workspace-list', { sync: true }), {
            attachTo: document.body,
            global: {
                mocks: {
                    $t: (key: string, params?: { name?: string; count?: number }) => {
                        return [key, params?.name ?? params?.count].filter((part) => part !== undefined).join(': ');
                    },
                },
                stubs: {
                    'sw-experience-studio-icon-button': await wrapTestComponent('sw-experience-studio-icon-button', {
                        sync: true,
                    }),
                },
            },
        });
        await flushPromises();

        return list;
    }

    function rows() {
        return wrapper.findAll('.sw-experience-studio-workspace-list__row');
    }

    function menuItems() {
        return Array.from(document.body.querySelectorAll<HTMLElement>('[role="menuitem"]'));
    }

    beforeEach(() => {
        allowedRoles = ['experience_studio.creator', 'experience_studio.editor', 'experience_studio.deleter'];
        jest.spyOn(Shopware.Service('acl'), 'can').mockImplementation((key) => !key || allowedRoles.includes(key));
        store = Shopware.Store.get('experienceStudioWorkspace' as never) as ExperienceStudioWorkspaceStore;
        store.$reset();
        loadWorkspaces = jest.spyOn(store, 'load').mockResolvedValue();
        store.workspaces = [
            workspace('bedroom', 'Bedroom relaunch', ['layout-a', 'layout-b']),
            workspace('autumn', 'Autumn refresh', ['layout-a']),
        ];
        store.total = 2;
    });

    afterEach(() => {
        wrapper?.unmount();
        jest.restoreAllMocks();
    });

    /** @characterization */
    it('loads the workspaces and lists each of them with its name', async () => {
        wrapper = await createWrapper();

        expect(loadWorkspaces).toHaveBeenCalledTimes(1);
        expect(wrapper.get('h2').text()).toBe('sw-experience-studio.workspace.manager.listTitle');
        expect(wrapper.attributes('aria-labelledby')).toBe(wrapper.get('h2').attributes('id'));
        expect(wrapper.findAll('.sw-experience-studio-workspace-list__name').map((name) => name.text())).toEqual([
            'Bedroom relaunch',
            'Autumn refresh',
        ]);
        expect(
            wrapper.findAll('.sw-experience-studio-workspace-list__icon [data-testid="mt-icon__regular-folder"]'),
        ).toHaveLength(2);
    });

    /**
     * An item is a layout on the canvas of the workspace. A layout with two previews is one item.
     * @characterization
     */
    it('shows the number of items of each workspace', async () => {
        const twoPreviews = workspace('previews', 'Two previews', ['layout-a']);
        twoPreviews.configuration.frames.push({ ...twoPreviews.configuration.frames[0], id: 'second-preview' });
        store.workspaces = [
            workspace('empty', 'Empty'),
            twoPreviews,
            workspace('bedroom', 'Bedroom relaunch', ['layout-a', 'layout-b']),
        ];
        wrapper = await createWrapper();

        expect(wrapper.findAll('.sw-experience-studio-workspace-list__count').map((count) => count.text())).toEqual([
            'sw-experience-studio.workspace.manager.itemCount: 0',
            'sw-experience-studio.workspace.manager.itemCount: 1',
            'sw-experience-studio.workspace.manager.itemCount: 2',
        ]);
    });

    /** @characterization */
    it('emits the workspace of the chosen row', async () => {
        wrapper = await createWrapper();

        await rows()[1].trigger('click');

        expect(wrapper.emitted('select')).toEqual([['autumn']]);
    });

    /** @characterization */
    it('offers to create a workspace next to the headline', async () => {
        wrapper = await createWrapper();

        const create = wrapper.get('.sw-experience-studio-workspace-list__create');
        expect(create.attributes('aria-label')).toBe('sw-experience-studio.workspace.manager.create');
        expect(create.find('[data-testid="mt-icon__regular-plus"]').exists()).toBe(true);
        await create.trigger('click');

        expect(wrapper.emitted('create')).toEqual([[]]);
    });

    /** @characterization */
    it('lets viewers open workspaces without offering write actions', async () => {
        allowedRoles = ['experience_studio.viewer'];
        wrapper = await createWrapper();

        expect(wrapper.find('.sw-experience-studio-workspace-list__menu').exists()).toBe(false);
        const create = wrapper.get('.sw-experience-studio-workspace-list__create');
        expect(create.attributes('disabled')).toBeDefined();
        await create.trigger('click');
        expect(wrapper.emitted('create')).toBeUndefined();
        await rows()[1].trigger('click');
        expect(wrapper.emitted('select')).toEqual([['autumn']]);
    });

    /** @characterization */
    it.each([
        ['experience_studio.editor', 'sw-experience-studio.workspace.manager.rename'],
        ['experience_studio.deleter', 'global.default.delete'],
    ])('only offers the row action granted by %s', async (role, action) => {
        allowedRoles = [role];
        wrapper = await createWrapper();

        const menu = wrapper.findAll('.sw-experience-studio-workspace-list__menu')[0];
        expect(menu.attributes('aria-label')).toBe('sw-experience-studio.workspace.manager.actions: Bedroom relaunch');
        await menu.trigger('click');
        await flushPromises();

        expect(menuItems().map((item) => item.textContent?.trim())).toEqual([action]);
    });

    /** @characterization */
    it.each([
        ['rename', 'sw-experience-studio.workspace.manager.rename'],
        ['delete', 'global.default.delete'],
    ])('offers %s for the chosen row without opening that workspace', async (event, label) => {
        wrapper = await createWrapper();
        await wrapper.findAll('.sw-experience-studio-workspace-list__menu')[1].trigger('click');
        await flushPromises();

        const action = menuItems().find((item) => item.textContent?.trim() === label);
        expect(action).toBeDefined();
        action!.click();
        await flushPromises();

        expect(wrapper.emitted(event)).toEqual([[store.workspaces[1]]]);
        expect(wrapper.emitted('select')).toBeUndefined();
    });

    /** @characterization */
    it('shows the Meteor loader until the workspaces it asked for have loaded', async () => {
        let finishLoading = () => {};
        loadWorkspaces.mockReturnValue(
            new Promise<void>((resolve) => {
                finishLoading = resolve;
            }),
        );
        wrapper = await createWrapper();

        expect(wrapper.find('.mt-loader').exists()).toBe(true);
        expect(wrapper.find('.sw-experience-studio-workspace-list__items').exists()).toBe(false);

        finishLoading();
        await flushPromises();

        expect(wrapper.find('.mt-loader').exists()).toBe(false);
        expect(rows()).toHaveLength(2);
    });

    /**
     * The workspace switch of the toolbar reloads the workspaces of the same store each time it opens.
     * @characterization
     */
    it('keeps its rows while another part of the editor reloads the workspaces', async () => {
        wrapper = await createWrapper();

        store.isLoading = true;
        await flushPromises();

        expect(wrapper.find('.mt-loader').exists()).toBe(false);
        expect(rows()).toHaveLength(2);

        store.workspaces = [workspace('winter', 'Winter sale')];
        store.isLoading = false;
        await flushPromises();

        expect(wrapper.find('.mt-loader').exists()).toBe(false);
        expect(rows().map((row) => row.get('.sw-experience-studio-workspace-list__name').text())).toEqual([
            'Winter sale',
        ]);
    });

    /** @characterization */
    it('keeps its empty state while another part of the editor reloads the workspaces', async () => {
        store.workspaces = [];
        store.total = 0;
        wrapper = await createWrapper();

        store.isLoading = true;
        await flushPromises();

        expect(wrapper.find('.mt-loader').exists()).toBe(false);
        expect(wrapper.find('.sw-experience-studio-workspace-list__empty-state').exists()).toBe(true);
    });

    /** @characterization */
    it('offers a retry of the page that could not be loaded', async () => {
        store.loadError = true;
        store.page = 2;
        wrapper = await createWrapper();
        loadWorkspaces.mockClear();

        const error = wrapper.get('.sw-experience-studio-workspace-list__error');
        expect(error.text()).toContain('sw-experience-studio.workspace.manager.loadError');
        expect(wrapper.find('.sw-experience-studio-workspace-list__items').exists()).toBe(false);
        await error.get('button').trigger('click');

        expect(loadWorkspaces).toHaveBeenCalledWith(2);
    });

    /** @characterization */
    it('lets an editor without creator permission create the first workspace', async () => {
        allowedRoles = ['experience_studio.viewer', 'experience_studio.editor'];
        store.workspaces = [];
        store.total = 0;
        wrapper = await createWrapper();

        const emptyState = wrapper.get('.sw-experience-studio-workspace-list__empty-state');
        expect(emptyState.text()).toContain('sw-experience-studio.workspace.manager.emptyTitle');
        expect(emptyState.text()).toContain('sw-experience-studio.workspace.manager.emptyDescription');
        await emptyState.get('button').trigger('click');

        expect(wrapper.emitted('create')).toEqual([[]]);
    });

    /** @characterization */
    it('offers no creation to a viewer when no workspace exists', async () => {
        allowedRoles = ['experience_studio.viewer'];
        store.workspaces = [];
        store.total = 0;
        wrapper = await createWrapper();

        expect(wrapper.get('.sw-experience-studio-workspace-list__empty-state').find('button').exists()).toBe(false);
    });

    /** @characterization */
    it.each([0, 25])('hides the pagination when %s workspaces fit on one page', async (total) => {
        store.total = total;
        wrapper = await createWrapper();

        expect(wrapper.find('.mt-pagination').exists()).toBe(false);
    });

    /** @characterization */
    it('loads page two using the Meteor pagination controls', async () => {
        store.total = 30;
        loadWorkspaces.mockImplementation((page = 1) => {
            store.page = page as number;

            return Promise.resolve();
        });
        wrapper = await createWrapper();

        await wrapper.get('[data-testid="mt-pagination-next-page-button"]').trigger('click');
        await flushPromises();

        expect(loadWorkspaces).toHaveBeenLastCalledWith(2);
        expect(wrapper.get<HTMLInputElement>('[data-testid="mt-pagination-current-page-input"]').element.value).toBe('2');
        expect(wrapper.get('[data-testid="mt-pagination-next-page-button"]').attributes('disabled')).toBeDefined();
    });

    /**
     * The workspace switch of the toolbar loads the first page of the same store, so the list shows that page then.
     * @characterization
     */
    it('shows the page that the store loaded last', async () => {
        store.total = 30;
        store.page = 2;
        wrapper = await createWrapper();

        expect(wrapper.get<HTMLInputElement>('[data-testid="mt-pagination-current-page-input"]').element.value).toBe('2');

        store.page = 1;
        await flushPromises();

        expect(wrapper.get<HTMLInputElement>('[data-testid="mt-pagination-current-page-input"]').element.value).toBe('1');
    });
});
