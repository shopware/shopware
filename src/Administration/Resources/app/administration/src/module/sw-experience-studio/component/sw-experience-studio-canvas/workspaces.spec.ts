import { shallowMount, type VueWrapper } from '@vue/test-utils';
import { createWorkspaceConfiguration } from '../../util/workspace-configuration.util';

describe('canvas workspace restoration', () => {
    let wrapper: VueWrapper;

    afterEach(() => {
        wrapper?.unmount();
    });

    it('shows each frame language and updates it when the language changes', async () => {
        const frame = {
            id: 'preview',
            layout: { id: 'layout', name: 'Product page' },
            languageLabel: 'English',
            viewport: 'desktop',
            previewEntityId: null,
            isActive: true,
        };
        wrapper = shallowMount(await wrapTestComponent('sw-experience-studio-canvas', { sync: true }), {
            props: { frames: [frame] },
        });
        await flushPromises();

        expect(wrapper.get('.sw-experience-studio-canvas__frame-name').text()).toBe('Product page');
        expect(wrapper.get('.sw-experience-studio-canvas__frame-language').text()).toBe('English');

        await wrapper.setProps({ frames: [{ ...frame, languageLabel: 'German' }] });
        expect(wrapper.get('.sw-experience-studio-canvas__frame-language').text()).toBe('German');
        expect(wrapper.get('.sw-experience-studio-canvas__frame-language').attributes('title')).toBe('German');

        await wrapper.setProps({ frames: [{ ...frame, languageLabel: '' }] });
        expect(wrapper.find('.sw-experience-studio-canvas__frame-language').exists()).toBe(false);
    });

    it.each([
        0,
        1,
    ])('shows opened pages by default when entering a workspace with %i frames', async (frameCount) => {
        const configuration = createWorkspaceConfiguration();
        configuration.frames = Array.from({ length: frameCount }, () => ({
            id: 'layout-a',
            layoutId: 'layout-a',
            x: 0,
            y: 0,
            width: 700,
            height: 900,
            viewport: 'desktop',
            previewEntityId: null,
        }));
        wrapper = shallowMount(await wrapTestComponent('sw-experience-studio-canvas', { sync: true }), {
            slots: {
                layouts: '<div class="opened-pages">Opened pages</div>',
                structure: '<div class="page-tree">Tree</div>',
            },
            props: {
                workspaceConfiguration: configuration,
                frames: configuration.frames.map((frame) => ({
                    id: frame.layoutId,
                    layout: { id: 'layout-a', name: 'Layout' },
                    viewport: frame.viewport,
                    previewEntityId: null,
                    isActive: true,
                })),
            },
        });
        await flushPromises();

        expect(wrapper.get('.sw-experience-studio-canvas__sidebar .opened-pages').text()).toBe('Opened pages');
        expect(wrapper.find('.page-tree').exists()).toBe(false);
        expect(wrapper.find('.sw-experience-studio-canvas__panel--settings').exists()).toBe(false);
        expect(
            wrapper.find('.sw-experience-studio-canvas__sidebar .sw-experience-studio-settings-panel__header').exists(),
        ).toBe(false);
    });

    /** @characterization */
    it('lists the workspaces in the sidebar and shows the empty state in place of the canvas while it has no workspace', async () => {
        wrapper = shallowMount(await wrapTestComponent('sw-experience-studio-canvas', { sync: true }), {
            slots: {
                workspaces: '<div class="workspace-list">Workspaces</div>',
                'empty-state': '<button class="workspace-intro">New workspace</button>',
                layouts: '<div class="opened-pages">Opened pages</div>',
                structure: '<div class="page-tree">Tree</div>',
            },
            props: { hasWorkspace: false },
        });
        await flushPromises();

        const sidebar = wrapper.get('.sw-experience-studio-canvas__sidebar');
        const stage = wrapper.get('.sw-experience-studio-canvas__stage');
        expect(sidebar.get('.workspace-list').text()).toBe('Workspaces');
        expect(sidebar.attributes('aria-label')).toBe('sw-experience-studio.workspace.manager.listTitle');
        expect(wrapper.find('.opened-pages').exists()).toBe(false);
        expect(wrapper.find('.page-tree').exists()).toBe(false);
        expect(stage.get('.workspace-intro').text()).toBe('New workspace');
        expect(stage.attributes('inert')).toBeUndefined();
        expect(stage.find('.sw-experience-studio-canvas__background').exists()).toBe(false);
        expect(stage.find('.sw-experience-studio-canvas__world').exists()).toBe(false);
        expect(stage.find('.sw-experience-studio-canvas__zoom-controls').exists()).toBe(false);

        await wrapper.setProps({ hasWorkspace: true });

        expect(sidebar.get('.opened-pages').text()).toBe('Opened pages');
        expect(sidebar.attributes('aria-label')).toBe('sw-experience-studio.workspace.layouts.title');
        expect(wrapper.find('.workspace-list').exists()).toBe(false);
        expect(wrapper.find('.workspace-intro').exists()).toBe(false);
        expect(stage.find('.sw-experience-studio-canvas__background').exists()).toBe(true);
        expect(stage.find('.sw-experience-studio-canvas__world').exists()).toBe(true);
        expect(stage.find('.sw-experience-studio-canvas__zoom-controls').exists()).toBe(true);
    });

    it('shows opened pages by default when creating a standalone layout', async () => {
        wrapper = shallowMount(await wrapTestComponent('sw-experience-studio-canvas', { sync: true }), {
            slots: {
                layouts: '<div class="opened-pages">Opened pages</div>',
                structure: '<div class="page-tree">Tree</div>',
            },
        });
        await flushPromises();

        expect(wrapper.get('.sw-experience-studio-canvas__sidebar .opened-pages').text()).toBe('Opened pages');
        expect(wrapper.find('.page-tree').exists()).toBe(false);
    });

    it('keeps pointer resizing while resize handles no longer respond to arrow keys or appear in the tab order', async () => {
        const configuration = createWorkspaceConfiguration();
        configuration.frames = [
            {
                id: 'layout-a',
                layoutId: 'layout-a',
                x: 0,
                y: 0,
                width: 700,
                height: 500,
                viewport: 'custom',
                previewEntityId: null,
            },
        ];
        wrapper = shallowMount(await wrapTestComponent('sw-experience-studio-canvas', { sync: true }), {
            props: {
                workspaceConfiguration: configuration,
                frames: [
                    {
                        id: 'layout-a',
                        layout: { id: 'layout-a', name: 'Layout' },
                        viewport: 'custom',
                        previewEntityId: null,
                        isActive: true,
                    },
                ],
            },
        });
        await flushPromises();
        const frame = wrapper.get('[data-frame-id="layout-a"]');
        const handle = frame.get('.sw-experience-studio-canvas__resize-handle.is--e');
        const initialStyle = frame.attributes('style');
        expect(handle.attributes('tabindex')).toBe('-1');

        await handle.trigger('keydown', { key: 'ArrowRight' });
        await handle.trigger('keydown', { key: 'ArrowDown', shiftKey: true });
        expect(frame.attributes('style')).toBe(initialStyle);
        expect(wrapper.emitted('frame-viewport-change')).toBeUndefined();

        await handle.trigger('pointerdown', { button: 0, pointerId: 1, clientX: 100, clientY: 100 });
        const move = new MouseEvent('pointermove', { clientX: 140, clientY: 120 });
        Object.defineProperty(move, 'pointerId', { value: 1 });
        document.dispatchEvent(move);
        await flushPromises();
        document.dispatchEvent(new Event('pointerup'));
        await flushPromises();

        expect(frame.attributes('style')).toContain('width: 740px');
        expect(frame.attributes('style')).toContain('height: 500px');
        expect(wrapper.emitted('frame-viewport-change')).toContainEqual(['layout-a', 'custom']);
    });

    it('restores exact frame geometry and camera without autosaving', async () => {
        const configuration = createWorkspaceConfiguration();
        configuration.frames = [
            {
                id: 'layout-a',
                layoutId: 'layout-a',
                x: -120,
                y: 75,
                width: 641,
                height: 815,
                viewport: 'custom',
                previewEntityId: null,
            },
        ];
        configuration.canvas = { panX: 45, panY: -90, zoom: 0.75 };
        wrapper = shallowMount(await wrapTestComponent('sw-experience-studio-canvas', { sync: true }), {
            props: {
                workspaceConfiguration: configuration,
                frames: [
                    {
                        id: 'layout-a',
                        layout: { id: 'layout-a', name: 'Layout' },
                        viewport: 'custom',
                        previewEntityId: null,
                        isActive: true,
                    },
                ],
            },
        });
        await flushPromises();
        const frameStyle = wrapper.get('[data-frame-id="layout-a"]').attributes('style');
        expect(frameStyle).toContain('translate(-120px, 75px)');
        expect(frameStyle).toContain('width: 641px');
        expect(frameStyle).toContain('height: 815px');
        expect(wrapper.find('.sw-experience-studio-canvas__world').attributes('style')).toContain(
            'translate3d(45px, -90px, 0) scale(0.75)',
        );
        expect(wrapper.emitted('configuration-change')).toBeUndefined();
    });

    it('places a new frame next to a frame whose fractional position rounds into the gap', async () => {
        const configuration = createWorkspaceConfiguration();
        configuration.frames = [
            {
                id: 'layout-a',
                layoutId: 'layout-a',
                x: 1544.0166560931532,
                y: 13.271484375,
                width: 1480,
                height: 1118,
                viewport: 'desktop',
                previewEntityId: null,
            },
        ];
        const existingFrame = {
            id: 'layout-a',
            layout: { name: 'Layout' },
            viewport: 'desktop',
            previewEntityId: null,
            isActive: true,
        };
        wrapper = shallowMount(await wrapTestComponent('sw-experience-studio-canvas', { sync: true }), {
            props: {
                workspaceConfiguration: configuration,
                frames: [existingFrame],
            },
        });
        await flushPromises();

        await wrapper.setProps({
            frames: [
                existingFrame,
                { id: 'layout-b', layout: { name: 'New' }, viewport: 'desktop', previewEntityId: null, isActive: false },
            ],
        });
        await flushPromises();

        expect(wrapper.get('[data-frame-id="layout-b"]').attributes('style')).toContain(
            'translate(3084.016656093153px, 13.271484375px)',
        );
    });
});
