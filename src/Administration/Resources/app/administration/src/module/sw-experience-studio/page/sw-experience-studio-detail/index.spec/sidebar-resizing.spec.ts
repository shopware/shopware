import { shallowMount } from '@vue/test-utils';
import type { Component } from 'vue';
import canvasComponent from '../../../component/sw-experience-studio-canvas';
import detailComponent from '../index';
import '../../../store/experience-studio-workspace.store';
import { closeTestWorkspace, openTestWorkspace } from './active-workspace.fixtures';

const methods = (detailComponent as unknown as { methods: Record<string, (...args: unknown[]) => unknown> }).methods;

const SIDEBAR_RESIZER = '.sw-experience-studio-canvas__sidebar-resizer';
const SETTINGS_RESIZER = '.sw-experience-studio-settings-panel__resizer';

function mockPointerCapture(element: Element): { release: jest.Mock } {
    let capturedPointerId: number | null = null;
    const release = jest.fn(() => {
        capturedPointerId = null;
    });

    Object.assign(element, {
        setPointerCapture: (pointerId: number) => {
            capturedPointerId = pointerId;
        },
        hasPointerCapture: (pointerId: number) => capturedPointerId === pointerId,
        releasePointerCapture: release,
    });

    return { release };
}

function dispatchPointer(type: string, clientX = 0): void {
    document.dispatchEvent(new MouseEvent(type, { clientX }));
}

/**
 * @behavior
 * @see https://github.com/shopware/shopware/pull/23932
 * @seeException Decided in this pull request: labels in deep layouts need more room than a fixed width gives,
 * so the sidebar resizes by pointer and keyboard like the settings panel.
 */
describe('Experience Studio sidebar resizing', () => {
    let wrapper: ReturnType<typeof shallowMount> | null = null;

    beforeEach(() => {
        openTestWorkspace();
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        closeTestWorkspace();
        Shopware.Store.get('experienceStudioEditor').reset();
        jest.restoreAllMocks();
    });

    async function mountDetail(stubs: Record<string, Component> = {}): Promise<ReturnType<typeof shallowMount>> {
        wrapper = shallowMount(
            {
                ...detailComponent,
                created() {},
                mounted() {},
                beforeUnmount() {},
            } as Component,
            {
                global: {
                    provide: {
                        acl: { can: () => true },
                        repositoryFactory: { create: jest.fn() },
                        contentSystemLayoutWriteService: {
                            write: jest.fn(),
                            liveRevisionIds: jest.fn().mockResolvedValue({}),
                        },
                    },
                    mocks: { $route: { name: 'sw.experience.studio.detail', params: { id: 'layout-1' } } },
                    stubs: {
                        'sw-page': { template: '<div><slot name="content" /></div>' },
                        'sw-experience-studio-settings-panel': await wrapTestComponent(
                            'sw-experience-studio-settings-panel',
                            {
                                sync: true,
                            },
                        ),
                        'sw-experience-studio-panel-resizer': await wrapTestComponent('sw-experience-studio-panel-resizer', {
                            sync: true,
                        }),
                        'sw-experience-studio-canvas': canvasComponent,
                        'sw-experience-studio-toolbar': true,
                        'sw-experience-studio-sidebar-tree': true,
                        'sw-experience-studio-preview': true,
                        'sw-experience-studio-element-settings': true,
                        'sw-experience-studio-element-picker': true,
                        ...stubs,
                    },
                },
            },
        );
        jest.spyOn(wrapper.get('.sw-experience-studio-detail__workspace').element, 'getBoundingClientRect').mockReturnValue({
            width: 1200,
        } as DOMRect);
        await flushPromises();

        return wrapper;
    }

    const sidebarStyle = (view: ReturnType<typeof shallowMount>): CSSStyleDeclaration =>
        (view.get('.sw-experience-studio-canvas__sidebar').element as HTMLElement).style;

    /** @behavior */
    it('announces the sidebar separator and resizes it with the arrow keys', async () => {
        const view = await mountDetail();
        const separator = view.get(SIDEBAR_RESIZER);

        expect(separator.attributes()).toEqual(
            expect.objectContaining({
                role: 'separator',
                'aria-orientation': 'vertical',
                'aria-label': 'sw-experience-studio.detail.canvas.resizeSidebar',
                'aria-valuemin': '240',
                'aria-valuemax': '560',
                'aria-valuenow': '320',
                tabindex: '0',
            }),
        );
        expect(sidebarStyle(view).flexBasis).toBe('320px');

        const growKey = new KeyboardEvent('keydown', { key: 'ArrowRight', cancelable: true });
        separator.element.dispatchEvent(growKey);
        await flushPromises();
        expect(growKey.defaultPrevented).toBe(true);
        expect(separator.attributes('aria-valuenow')).toBe('340');
        expect(sidebarStyle(view).flexBasis).toBe('340px');

        await separator.trigger('keydown', { key: 'ArrowLeft' });
        expect(separator.attributes('aria-valuenow')).toBe('320');

        const unrelatedKey = new KeyboardEvent('keydown', { key: 'Tab', cancelable: true });
        separator.element.dispatchEvent(unrelatedKey);
        await flushPromises();
        expect(unrelatedKey.defaultPrevented).toBe(false);
        expect(separator.attributes('aria-valuenow')).toBe('320');
    });

    /** @behavior */
    it('widens the sidebar when its handle is dragged to the right and releases the pointer afterwards', async () => {
        const view = await mountDetail();
        const separator = view.get(SIDEBAR_RESIZER);
        const { release } = mockPointerCapture(separator.element);

        await separator.trigger('pointerdown', { clientX: 320, pointerId: 3 });
        expect(view.get('.sw-experience-studio-detail__workspace').classes()).toContain('is-resizing');
        expect(view.get('.sw-experience-studio-canvas__sidebar').classes()).toContain('is--resizing');

        dispatchPointer('pointermove', 400);
        await flushPromises();
        expect(separator.attributes('aria-valuenow')).toBe('400');
        expect(sidebarStyle(view).flexBasis).toBe('400px');

        dispatchPointer('pointermove', 1000);
        await flushPromises();
        expect(separator.attributes('aria-valuenow')).toBe('560');

        dispatchPointer('pointermove', 0);
        await flushPromises();
        expect(separator.attributes('aria-valuenow')).toBe('240');

        dispatchPointer('pointerup');
        await flushPromises();
        expect(release).toHaveBeenCalledWith(3);
        expect(view.get('.sw-experience-studio-detail__workspace').classes()).not.toContain('is-resizing');
        expect(view.get('.sw-experience-studio-canvas__sidebar').classes()).not.toContain('is--resizing');

        dispatchPointer('pointermove', 500);
        await flushPromises();
        expect(separator.attributes('aria-valuenow')).toBe('240');
    });

    /** @characterization */
    it('ends an active settings resize when the sidebar resize starts', async () => {
        const view = await mountDetail();
        await view.getComponent(canvasComponent as Component).setData({ isSettingsOpen: true });
        const settingsSeparator = view.get(SETTINGS_RESIZER);
        const sidebarSeparator = view.get(SIDEBAR_RESIZER);
        const settingsCapture = mockPointerCapture(settingsSeparator.element);
        mockPointerCapture(sidebarSeparator.element);

        await settingsSeparator.trigger('pointerdown', { clientX: 900, pointerId: 1 });
        dispatchPointer('pointermove', 880);
        await flushPromises();
        expect(settingsSeparator.attributes('aria-valuenow')).toBe('340');

        await sidebarSeparator.trigger('pointerdown', { clientX: 320, pointerId: 2 });
        expect(settingsCapture.release).toHaveBeenCalledWith(1);
        expect(view.get('.sw-experience-studio-canvas__panel--settings').classes()).not.toContain('is--resizing');

        dispatchPointer('pointermove', 360);
        await flushPromises();
        expect(sidebarSeparator.attributes('aria-valuenow')).toBe('360');
        expect(settingsSeparator.attributes('aria-valuenow')).toBe('340');

        dispatchPointer('pointerup');
    });

    /** @characterization */
    it('opens the element picker in the space that starts where the resized sidebar ends', async () => {
        const pickerStub = {
            name: 'test-picker',
            props: ['open', 'anchorElement'],
            template: '<div class="test-picker"></div>',
        };
        const view = await mountDetail({
            'sw-experience-studio-sidebar-tree': {
                emits: ['add-element'],
                template: `<button class="test-add" @click="$emit('add-element', { parentElementId: null, slotName: null })"></button>`,
            },
            'sw-experience-studio-element-picker': pickerStub,
        });
        const pickerArea = view.get('.sw-experience-studio-detail__element-picker-area').element as HTMLElement;

        expect(pickerArea.style.left).toBe('320px');

        await view.get(SIDEBAR_RESIZER).trigger('keydown', { key: 'ArrowRight' });
        expect(pickerArea.style.left).toBe('340px');

        await view.getComponent(canvasComponent as Component).setData({ activePanel: 'structure' });
        await view.get('.test-add').trigger('click');

        const picker = view.getComponent(pickerStub);
        expect(picker.props('open')).toBe(true);
        expect(picker.props('anchorElement')).toBe(pickerArea);
    });

    /** @characterization */
    it('does not change the sidebar width when no pointer resize is active', () => {
        const vm = { isResizingSidebar: false, sidebarWidth: 320, resizeStartX: 0, resizeStartWidth: 320 };

        methods.onSidebarResizeMove.call(vm, { clientX: 200 } as PointerEvent);

        expect(vm.sidebarWidth).toBe(320);
    });

    /** @characterization */
    it('narrows the settings panel bound by the space the wider sidebar takes', () => {
        const vm = {
            sidebarWidth: 320,
            elementSettingsWidth: 592,
            getElementSettingsMaxWidth: methods.getElementSettingsMaxWidth,
            setElementSettingsWidth: methods.setElementSettingsWidth,
            $refs: {
                workspace: { getBoundingClientRect: () => ({ width: 1200 }) },
            },
        };

        methods.setSidebarWidth.call(vm, 400);
        expect(vm.sidebarWidth).toBe(400);
        expect(vm.elementSettingsWidth).toBe(512);
        expect(methods.getElementSettingsMaxWidth.call(vm)).toBe(512);

        methods.setSidebarWidth.call(vm, 100);
        expect(vm.sidebarWidth).toBe(240);
        expect(methods.getElementSettingsMaxWidth.call(vm)).toBe(672);
        expect(vm.elementSettingsWidth).toBe(512);
    });

    /** @characterization */
    it('stops an active sidebar resize when the page unmounts', () => {
        const removeDocumentListener = jest.spyOn(document, 'removeEventListener');
        const resizeMoveHandler = jest.fn();
        const vm = {
            diagnoseTimeoutId: null,
            historyKeydownHandler: null,
            isResizingElementSettings: false,
            isResizingSidebar: true,
            resizeMoveHandler,
            resizeEndHandler: jest.fn(),
            resizeHandle: null,
            resizePointerId: null,
            scheduleWorkspaceSetup: jest.fn(() => Promise.resolve()),
            workspaceStore: { flush: jest.fn() },
            editorStore: { reset: jest.fn() },
            stopPanelResize: methods.stopPanelResize,
        };

        (detailComponent as unknown as { beforeUnmount: () => void }).beforeUnmount.call(vm);

        expect(removeDocumentListener).toHaveBeenCalledWith('pointermove', resizeMoveHandler);
        expect(vm.isResizingSidebar).toBe(false);
        expect(vm.resizeMoveHandler).toBeNull();
    });
});
