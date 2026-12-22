import { mount } from '@vue/test-utils';
import { h } from 'vue';

async function createWrapper(props: { viewport?: string; allowOpenAnother?: boolean; canOpenPreview?: boolean } = {}) {
    return mount(await wrapTestComponent('sw-experience-studio-frame-toolbar', { sync: true }), {
        props: { viewport: 'desktop', label: 'Preview actions', ...props },
        slots: {
            controls: '<button class="test-undo">Undo</button>',
            menu: ({ popoverClass }: { popoverClass: string }) =>
                h('input', { 'aria-label': 'Preview entity', 'data-popover-class': popoverClass }),
        },
        global: {
            stubs: {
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
 * The canvas and the single editor show the same tools for a preview, see rules R3 and R4 of
 * specs/content/experience-studio/layout-single-editor.md.
 * @behavior
 * @see specs/content/experience-studio/layout-single-editor.md
 * @seeException The decision is the agreed spec ES-SINGLE-EDITOR, which no GitHub thread holds.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-frame-toolbar', () => {
    let wrapper: Awaited<ReturnType<typeof createWrapper>>;

    afterEach(() => {
        wrapper?.unmount();
    });

    /** @behavior */
    it('shows undo and redo, the viewports and the preview options of one preview', async () => {
        wrapper = await createWrapper({ viewport: 'mobile' });
        const viewports = wrapper.get('[role="group"][aria-label="sw-experience-studio.detail.canvas.viewportToolbar"]');

        expect(wrapper.find('.sw-experience-studio-frame-toolbar__history .test-undo').exists()).toBe(true);
        expect(viewports.findAll('button').map((button) => button.attributes('aria-label'))).toEqual([
            'sw-experience-studio.detail.toolbar.viewportMobile',
            'sw-experience-studio.detail.toolbar.viewportTablet',
            'sw-experience-studio.detail.toolbar.viewportDesktop',
        ]);
        expect(viewports.findAll('button').map((button) => button.attributes('aria-pressed'))).toEqual([
            'true',
            'false',
            'false',
        ]);
        expect(wrapper.get('.sw-experience-studio-frame-menu').attributes('aria-label')).toBe('Preview actions');
        expect(wrapper.get('input[aria-label="Preview entity"]').attributes('data-popover-class')).toMatch(
            /^experience-studio-frame-menu-.+-entity-results$/,
        );
    });

    /** @behavior */
    it('tells which viewport, translation or second preview the merchant asks for', async () => {
        wrapper = await createWrapper();

        await wrapper.get('button[aria-label="sw-experience-studio.detail.toolbar.viewportTablet"]').trigger('click');
        await wrapper.get('.sw-experience-studio-frame-menu__translate').trigger('click');
        await wrapper.get('.sw-experience-studio-frame-menu__open-another').trigger('click');

        expect(wrapper.emitted('viewport-change')).toEqual([['tablet-landscape']]);
        expect(wrapper.emitted('translate')).toEqual([[]]);
        expect(wrapper.emitted('open-another')).toEqual([[]]);
    });

    /** @behavior */
    it('offers no second preview when the editor has only one', async () => {
        wrapper = await createWrapper({ allowOpenAnother: false });

        expect(wrapper.find('.sw-experience-studio-frame-menu__open-another').exists()).toBe(false);
        expect(wrapper.find('.sw-experience-studio-frame-menu__translate').exists()).toBe(true);
    });

    /** @characterization */
    it('offers the preview tab only for a layout with a saved state', async () => {
        wrapper = await createWrapper({ canOpenPreview: false });

        expect(wrapper.get('.sw-experience-studio-frame-menu__open-preview').attributes('disabled')).toBeDefined();

        wrapper.unmount();
        wrapper = await createWrapper({ canOpenPreview: true });
        await wrapper.get('.sw-experience-studio-frame-menu__open-preview').trigger('click');

        expect(wrapper.emitted('open-preview')).toEqual([[]]);
    });
});
