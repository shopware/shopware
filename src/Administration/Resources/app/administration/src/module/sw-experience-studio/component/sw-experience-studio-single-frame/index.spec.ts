import { flushPromises, mount } from '@vue/test-utils';
import type { CanvasFrame, Viewport } from '../sw-experience-studio-canvas/canvas.config';
import { tooltipWithPosition } from '../sw-experience-studio-icon-button/index.spec/tooltip-with-position';

function createFrame(viewport: Viewport = 'desktop'): CanvasFrame {
    return {
        id: 'preview',
        label: 'Summer sale',
        languageLabel: 'German',
        ariaLabel: 'Summer sale, desktop',
        layout: { id: 'summer-sale', name: 'Summer sale' } as CanvasFrame['layout'],
        selectedElementId: null,
        viewport,
        previewEntityId: null,
        isActive: true,
    };
}

async function createWrapper(props: Record<string, unknown> = {}) {
    return mount(await wrapTestComponent('sw-experience-studio-single-frame', { sync: true }), {
        props: { frames: [createFrame()], layoutName: 'Summer sale', ...props },
        slots: {
            structure: '<div class="test-structure">Structure</div>',
            preview: '<div class="test-preview">Preview</div>',
            settings: '<div class="test-settings">Settings</div>',
            'frame-controls': `<template #frame-controls="{ tooltipPosition }">
                <button class="test-undo" :data-tooltip-position="tooltipPosition">Undo</button>
            </template>`,
        },
        global: {
            directives: { tooltip: tooltipWithPosition },
            stubs: {
                'sw-experience-studio-settings-panel': await wrapTestComponent('sw-experience-studio-settings-panel', {
                    sync: true,
                }),
                'sw-experience-studio-panel-resizer': await wrapTestComponent('sw-experience-studio-panel-resizer', {
                    sync: true,
                }),
                'sw-experience-studio-frame-toolbar': await wrapTestComponent('sw-experience-studio-frame-toolbar', {
                    sync: true,
                }),
                'sw-experience-studio-frame-menu': await wrapTestComponent('sw-experience-studio-frame-menu', {
                    sync: true,
                }),
                'sw-experience-studio-viewport-switch': await wrapTestComponent('sw-experience-studio-viewport-switch', {
                    sync: true,
                }),
                'sw-experience-studio-icon-button': await wrapTestComponent('sw-experience-studio-icon-button', {
                    sync: true,
                }),
            },
        },
    });
}

/**
 * The layout of the single editor: the structure, one preview and the settings. Rules R2 and R4 of
 * specs/content/experience-studio/layout-single-editor.md say what the merchant gets from it. Where each part is, and
 * how wide, is design and not part of the spec.
 * @behavior
 * @see specs/content/experience-studio/layout-single-editor.md
 * @seeException The decision is the agreed spec ES-SINGLE-EDITOR, which no GitHub thread holds.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-single-frame', () => {
    let wrapper: Awaited<ReturnType<typeof createWrapper>>;

    afterEach(() => {
        wrapper?.unmount();
    });

    /** @characterization */
    it('shows the structure, the preview with its tools, and the settings at the same time', async () => {
        wrapper = await createWrapper();

        expect(wrapper.find('.sw-experience-studio-single-frame__sidebar .test-structure').exists()).toBe(true);
        expect(wrapper.find('[role="toolbar"] .test-undo').exists()).toBe(true);
        expect(wrapper.findAll('.sw-experience-studio-single-frame__preview')).toHaveLength(1);
        expect(wrapper.find('[data-frame-id="preview"] .test-preview').exists()).toBe(true);
        expect(wrapper.find('.sw-experience-studio-single-frame__settings .test-settings').exists()).toBe(true);
        expect(wrapper.find('.sw-experience-studio-settings-panel__close').exists()).toBe(false);
    });

    /** @behavior */
    it('offers the viewports, the preview options, the translations and the preview tab, and no second preview', async () => {
        wrapper = await createWrapper();
        const viewports = wrapper.get('[aria-label="sw-experience-studio.detail.canvas.viewportToolbar"]');

        expect(viewports.findAll('button').map((button) => button.attributes('aria-label'))).toEqual([
            'sw-experience-studio.detail.toolbar.viewportMobile',
            'sw-experience-studio.detail.toolbar.viewportTablet',
            'sw-experience-studio.detail.toolbar.viewportDesktop',
        ]);
        expect(wrapper.find('.sw-experience-studio-frame-menu__open-another').exists()).toBe(false);

        await viewports.get('[aria-label="sw-experience-studio.detail.toolbar.viewportMobile"]').trigger('click');
        await wrapper.get('.sw-experience-studio-frame-menu__translate').trigger('click');
        await wrapper.get('.sw-experience-studio-frame-menu__open-preview').trigger('click');

        expect(wrapper.emitted('frame-open-preview')).toEqual([['preview']]);
        expect(wrapper.emitted('frame-viewport-change')).toEqual([
            [
                'preview',
                'mobile',
            ],
        ]);
        expect(wrapper.emitted('frame-translate')).toEqual([['preview']]);
    });

    /** @characterization */
    it('puts the tools of the preview where the editor page asks for them, such as its toolbar', async () => {
        const toolbar = document.createElement('div');
        wrapper = await createWrapper({ toolbarTarget: toolbar });

        expect(toolbar.querySelector('[role="toolbar"] .test-undo')).not.toBeNull();
        expect(wrapper.find('.sw-experience-studio-single-frame__stage [role="toolbar"]').exists()).toBe(false);

        toolbar
            .querySelector<HTMLButtonElement>('[aria-label="sw-experience-studio.detail.toolbar.viewportMobile"]')
            ?.click();
        await flushPromises();

        expect(wrapper.emitted('frame-viewport-change')).toEqual([
            [
                'preview',
                'mobile',
            ],
        ]);
    });

    /** @characterization */
    it('opens the tooltips of the tools below them in the toolbar of the editor page, which has no room above', async () => {
        const toolbar = document.createElement('div');
        wrapper = await createWrapper({ toolbarTarget: toolbar });
        const positions = Array.from(toolbar.querySelectorAll('[tooltip-mock-position]')).map((tool) =>
            tool.getAttribute('tooltip-mock-position'),
        );

        // The three viewports, the translations and the preview tab.
        expect(positions).toEqual([
            'bottom',
            'bottom',
            'bottom',
            'bottom',
            'bottom',
        ]);
        // Undo and redo come from the editor page, which learns the side from the slot.
        expect(toolbar.querySelector('.test-undo')?.getAttribute('data-tooltip-position')).toBe('bottom');
    });

    /** @characterization */
    it('opens the tooltips of the tools above them while the tools are above the preview', async () => {
        wrapper = await createWrapper();
        const tools = wrapper.get('.sw-experience-studio-single-frame__stage [role="toolbar"]');

        expect(tools.findAll('[tooltip-mock-position]').map((tool) => tool.attributes('tooltip-mock-position'))).toEqual([
            'top',
            'top',
            'top',
            'top',
            'top',
        ]);
        expect(tools.get('.test-undo').attributes('data-tooltip-position')).toBe('top');
    });

    /** @characterization */
    it.each([
        { viewport: 'mobile', width: '375px' },
        { viewport: 'tablet-landscape', width: '768px' },
        { viewport: 'desktop', width: '100%' },
    ] as const)('shows the viewport $viewport $width wide', async ({ viewport, width }) => {
        wrapper = await createWrapper({ frames: [createFrame(viewport)] });

        const preview = wrapper.get<HTMLElement>('.sw-experience-studio-single-frame__preview');

        expect(preview.element.style.width).toBe(width);
        expect(preview.element.style.transform).toBe('');
        expect(preview.classes()).toContain(`is--${viewport}`);
    });

    /** @characterization */
    it('lets the merchant change the widths of the structure and the settings as on the canvas', async () => {
        wrapper = await createWrapper({ sidebarWidth: 360, settingsWidth: 420, settingsMaxWidth: 640 });
        const structureHandle = wrapper.get('.sw-experience-studio-single-frame__sidebar-resizer');
        const settingsHandle = wrapper.get('.sw-experience-studio-settings-panel__resizer');

        expect(wrapper.get<HTMLElement>('.sw-experience-studio-single-frame__sidebar').element.style.flexBasis).toBe(
            '360px',
        );
        expect(wrapper.get<HTMLElement>('.sw-experience-studio-single-frame__settings').element.style.flexBasis).toBe(
            '420px',
        );
        expect(structureHandle.attributes()).toMatchObject({ role: 'separator', 'aria-valuenow': '360', tabindex: '0' });
        expect(settingsHandle.attributes()).toMatchObject({
            role: 'separator',
            'aria-valuenow': '420',
            'aria-valuemax': '640',
            tabindex: '0',
        });

        await structureHandle.trigger('pointerdown');
        await structureHandle.trigger('keydown', { key: 'ArrowRight' });
        await settingsHandle.trigger('pointerdown');
        await settingsHandle.trigger('keydown', { key: 'ArrowLeft' });

        expect(wrapper.emitted('sidebar-resize-start')).toHaveLength(1);
        expect(wrapper.emitted('sidebar-resize-keydown')).toHaveLength(1);
        expect(wrapper.emitted('settings-resize-start')).toHaveLength(1);
        expect(wrapper.emitted('settings-resize-keydown')).toHaveLength(1);
    });

    /** @characterization */
    it('closes only what the editor page allows to close, such as the translations', async () => {
        wrapper = await createWrapper({ settingsClosable: true, settingsTitle: 'Translations' });

        expect(wrapper.get('.sw-experience-studio-settings-panel__header h2').text()).toBe('Translations');

        await wrapper.get('.sw-experience-studio-settings-panel__close').trigger('click');

        expect(wrapper.emitted('settings-close')).toHaveLength(1);
    });

    /** @characterization */
    it('shows no preview while the editor has no item open', async () => {
        wrapper = await createWrapper({ frames: [] });

        expect(wrapper.find('.sw-experience-studio-single-frame__stage').exists()).toBe(false);
        expect(wrapper.find('.sw-experience-studio-single-frame__settings').exists()).toBe(true);
    });
});
