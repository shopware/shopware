import { DOMWrapper, mount } from '@vue/test-utils';
import '../../store/experience-studio-workspace.store';
import type { ExperienceStudioWorkspaceStore } from '../../store/experience-studio-workspace.store';
import type { ContentWorkspace } from '../../types/workspace.types';
import { createWorkspaceConfiguration } from '../../util/workspace-configuration.util';

function workspace(id: string, name: string): ContentWorkspace {
    return { id, name, configuration: createWorkspaceConfiguration() } as ContentWorkspace;
}

/** @sw-package discovery */
describe('Experience Studio workspace dialogs', () => {
    let wrapper: Awaited<ReturnType<typeof createWrapper>>;
    let store: ExperienceStudioWorkspaceStore;

    async function createWrapper(methodOverrides: Record<string, (...args: never[]) => unknown> = {}) {
        // Exercise the page's template and dialog handlers without booting the layout editor.
        const component = (await wrapTestComponent('sw-experience-studio-detail', { sync: true })) as unknown as {
            template: string;
            data: () => Record<string, unknown>;
            computed: Record<string, () => unknown>;
            methods: Record<string, (...args: unknown[]) => unknown>;
        };

        const page = mount(
            {
                template: component.template,
                inject: ['acl'],
                data() {
                    return component.data();
                },
                computed: {
                    ...component.computed,
                    layoutId: () => '',
                    availablePickerElements: () => [],
                    previewEntityType: () => null,
                },
                methods: { ...component.methods, ...methodOverrides },
            },
            {
                attachTo: document.body,
                global: {
                    provide: {
                        contentSystemLayoutWriteService: {
                            write: jest.fn(),
                            liveRevisionIds: jest.fn().mockResolvedValue({}),
                        },
                        shortcutService: { startEventListener: jest.fn(), stopEventListener: jest.fn() },
                    },
                    stubs: {
                        'sw-page': { template: '<div><slot name="content" /></div>' },
                        'sw-experience-studio-toolbar': true,
                        // The canvas shows the workspaces in its sidebar and what a workspace is for on its stage while
                        // it has no workspace, and the open layouts in its sidebar once it has one.
                        'sw-experience-studio-canvas': {
                            props: ['allowCreate', 'hasWorkspace'],
                            template: `
                                <div
                                    class="test-canvas"
                                    :data-allow-create="allowCreate"
                                    :data-has-workspace="hasWorkspace"
                                >
                                    <slot v-if="!hasWorkspace" name="workspaces" />
                                    <slot v-if="!hasWorkspace" name="empty-state" />
                                    <slot v-if="hasWorkspace" name="layouts" :open-structure="() => {}" />
                                </div>`,
                        },
                        'sw-experience-studio-element-picker': true,
                        'sw-experience-studio-workspace-list': await wrapTestComponent(
                            'sw-experience-studio-workspace-list',
                            { sync: true },
                        ),
                        'sw-experience-studio-workspace-intro': await wrapTestComponent(
                            'sw-experience-studio-workspace-intro',
                            { sync: true },
                        ),
                        'sw-experience-studio-icon-button': await wrapTestComponent('sw-experience-studio-icon-button', {
                            sync: true,
                        }),
                        'sw-modal': await wrapTestComponent('sw-modal', { sync: true }),
                    },
                },
            },
        );
        await flushPromises();
        await jest.advanceTimersByTimeAsync(0);

        return page;
    }

    function list() {
        return wrapper.find('.sw-experience-studio-workspace-list');
    }

    function intro() {
        return wrapper.find('.sw-experience-studio-workspace-intro');
    }

    beforeEach(() => {
        jest.spyOn(Shopware.Service('acl'), 'can').mockReturnValue(true);
        jest.useFakeTimers({ doNotFake: ['setImmediate'] });
        store = Shopware.Store.get('experienceStudioWorkspace' as never) as ExperienceStudioWorkspaceStore;
        store.$reset();
        jest.spyOn(store, 'load').mockResolvedValue();
        store.workspaces = [workspace('other', 'Shared workspace')];
        store.total = 1;
    });

    afterEach(async () => {
        wrapper?.unmount();
        await jest.advanceTimersByTimeAsync(400);
        jest.useRealTimers();
        jest.restoreAllMocks();
    });

    /** @characterization */
    it('lists the workspaces in the sidebar of the canvas until a workspace is open', async () => {
        wrapper = await createWrapper();

        expect(wrapper.get('.test-canvas').attributes('data-has-workspace')).toBe('false');
        expect(list().text()).toContain('Shared workspace');
        expect(document.body.querySelector('.mt-modal')).toBeNull();

        store.activeWorkspace = workspace('other', 'Shared workspace');
        await flushPromises();

        expect(wrapper.get('.test-canvas').attributes('data-has-workspace')).toBe('true');
        expect(list().exists()).toBe(false);
    });

    /** @characterization */
    it('says that no layouts are open only once the chosen workspace has loaded', async () => {
        wrapper = await createWrapper();
        const emptyState = () => wrapper.find('.sw-experience-studio-detail__layouts-empty-state');

        await wrapper.setData({ isLoading: true });

        expect(list().exists()).toBe(false);
        expect(wrapper.get('.sw-experience-studio-detail__layout-actions').text()).toContain(
            'sw-experience-studio.workspace.layouts.title',
        );
        expect(emptyState().exists()).toBe(false);

        store.activeWorkspace = workspace('other', 'Shared workspace');
        await wrapper.setData({ isLoading: false });
        await flushPromises();

        expect(emptyState().text()).toContain('sw-experience-studio.workspace.layouts.emptyTitle');
    });

    /** @characterization */
    it('says what a workspace is for on the stage of the canvas until a workspace is open', async () => {
        wrapper = await createWrapper();

        expect(intro().get('.sw-experience-studio-workspace-intro__title').text()).toBe(
            'sw-experience-studio.workspace.intro.title',
        );

        store.activeWorkspace = workspace('other', 'Shared workspace');
        await flushPromises();

        expect(intro().exists()).toBe(false);
    });

    /** @characterization */
    it('creates and opens a workspace from what the stage says about workspaces', async () => {
        const create = jest.spyOn(store, 'create').mockResolvedValue({ id: 'planned' } as ContentWorkspace);
        const open = jest.fn().mockResolvedValue(undefined);
        wrapper = await createWrapper({ openWorkspace: open });

        await intro().get('.sw-experience-studio-workspace-intro__create').trigger('click');
        await flushPromises();
        await jest.advanceTimersByTimeAsync(400);

        const dialog = new DOMWrapper(document.body).get('.sw-modal');
        expect(dialog.get('.sw-modal__title').text()).toBe('sw-experience-studio.workspace.manager.create');
        await dialog.get('input').setValue('Spring campaign');
        await dialog.get('form').trigger('submit');
        await flushPromises();

        expect(create).toHaveBeenCalledWith('Spring campaign');
        expect(open).toHaveBeenCalledWith('planned');
    });

    /** @characterization */
    it('opens the workspace of the chosen row', async () => {
        const open = jest.fn().mockResolvedValue(undefined);
        wrapper = await createWrapper({ openWorkspace: open });

        await list().get('.sw-experience-studio-workspace-list__row').trigger('click');
        await flushPromises();

        expect(open).toHaveBeenCalledWith('other');
    });

    it('creates and opens the first workspace for an editor without layout creation permission', async () => {
        jest.spyOn(Shopware.Service('acl'), 'can').mockImplementation(
            (key) => !key || ['experience_studio.viewer', 'experience_studio.editor'].includes(key),
        );
        store.workspaces = [];
        store.total = 0;
        const create = jest.spyOn(store, 'create').mockResolvedValue({ id: 'first' } as ContentWorkspace);
        const open = jest.fn().mockResolvedValue(undefined);
        wrapper = await createWrapper({ openWorkspace: open });

        expect(wrapper.get('sw-experience-studio-toolbar-stub').attributes('allow-save')).toBe('true');
        expect(wrapper.get('.test-canvas').attributes('data-allow-create')).toBe('false');
        const button = list().get<HTMLButtonElement>('.sw-experience-studio-workspace-list__create');
        expect(button.element.disabled).toBe(false);
        await button.trigger('click');
        await flushPromises();
        await jest.advanceTimersByTimeAsync(400);

        const dialog = new DOMWrapper(document.body).get('.sw-modal');
        const input = dialog.get('input');
        await input.setValue('First workspace');
        await dialog.get('form').trigger('submit');
        await flushPromises();

        expect(create).toHaveBeenCalledWith('First workspace');
        expect(open).toHaveBeenCalledWith('first');
    });

    it.each([
        [
            'rename',
            'sw-experience-studio.workspace.manager.rename',
        ],
        [
            'delete',
            'global.default.delete',
        ],
    ])('opens the %s dialog and returns to the list repeatedly using the real modal', async (action, label) => {
        wrapper = await createWrapper();
        await flushPromises();

        for (let attempt = 0; attempt < 2; attempt += 1) {
            await list().get('.sw-experience-studio-workspace-list__menu').trigger('click');
            await flushPromises();

            const menuItem = Array.from(document.body.querySelectorAll<HTMLElement>('[role="menuitem"]')).find(
                (item) => item.textContent?.trim() === label,
            );
            expect(menuItem).toBeDefined();
            menuItem!.click();
            await flushPromises();
            await jest.advanceTimersByTimeAsync(400);

            const dialog = document.body.querySelector<HTMLElement>('.sw-modal')!;
            expect(dialog.querySelector('.sw-modal__title')?.textContent?.trim()).toBe(
                action === 'rename'
                    ? 'sw-experience-studio.workspace.manager.rename'
                    : 'sw-experience-studio.workspace.manager.deleteTitle',
            );
            expect(dialog.querySelector<HTMLInputElement>('input')?.value).toBe(
                action === 'rename' ? 'Shared workspace' : undefined,
            );

            const cancel = Array.from(dialog.querySelectorAll('button')).find(
                (button) => button.textContent?.trim() === 'global.default.cancel',
            )!;
            cancel.click();
            await flushPromises();
            await jest.advanceTimersByTimeAsync(400);

            expect(document.body.querySelector('.sw-modal')).toBeNull();
            expect(list().get('.sw-experience-studio-workspace-list__name').text()).toBe('Shared workspace');
        }
    });
});
