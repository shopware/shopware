import { mount } from '@vue/test-utils';

async function createWrapper(props: Record<string, unknown> = {}, slots: Record<string, string> = {}) {
    return mount(await wrapTestComponent('sw-experience-studio-settings-panel', { sync: true }), {
        props: { width: 400, maxWidth: 640, ...props },
        slots: { default: '<div class="test-settings">Settings of the element</div>', ...slots },
        global: {
            stubs: {
                'sw-experience-studio-panel-resizer': await wrapTestComponent('sw-experience-studio-panel-resizer', {
                    sync: true,
                }),
                'sw-experience-studio-icon-button': await wrapTestComponent('sw-experience-studio-icon-button', {
                    sync: true,
                }),
            },
        },
    });
}

describe('src/module/sw-experience-studio/component/sw-experience-studio-settings-panel', () => {
    const closeButton = '.sw-experience-studio-settings-panel__close';
    const handle = '.sw-experience-studio-settings-panel__resizer';

    /** @characterization */
    it('names the panel with its title, for the eye and for screen readers', async () => {
        const wrapper = await createWrapper({ title: 'Translations' });

        expect(wrapper.get('h2').text()).toBe('Translations');
        expect(wrapper.attributes('aria-label')).toBe('Translations');
    });

    /** @characterization */
    it('names the panel "Settings" when it has no title', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.get('h2').text()).toBe('sw-experience-studio.detail.canvas.settings');
        expect(wrapper.attributes('aria-label')).toBe('sw-experience-studio.detail.canvas.settings');
    });

    /** @characterization */
    it('shows the content of the parent', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.get('.sw-experience-studio-settings-panel__content .test-settings').text()).toBe(
            'Settings of the element',
        );
    });

    /** @characterization */
    it('asks the parent to close the panel', async () => {
        const wrapper = await createWrapper();

        await wrapper.get(closeButton).trigger('click');

        expect(wrapper.get(closeButton).attributes('aria-label')).toBe('sw-experience-studio.detail.canvas.closePanel');
        expect(wrapper.emitted('close')).toHaveLength(1);
    });

    /** @characterization */
    it('offers no close button for a panel that stays open', async () => {
        const wrapper = await createWrapper({ closable: false });

        expect(wrapper.find(closeButton).exists()).toBe(false);
    });

    /** @characterization */
    it('keeps a toolbar above the content, so that it does not scroll away with it', async () => {
        const wrapper = await createWrapper({}, { toolbar: '<div class="test-toolbar">Language</div>' });

        expect(wrapper.get('.test-toolbar').text()).toBe('Language');
        expect(wrapper.find('.sw-experience-studio-settings-panel__content .test-toolbar').exists()).toBe(false);
        expect(wrapper.find('.sw-experience-studio-settings-panel__header .test-toolbar').exists()).toBe(false);
    });

    /** @characterization */
    it('tells the width and its limits on the handle, and is at least 320 wide without another limit', async () => {
        const wrapper = await createWrapper();
        const wide = await createWrapper({ minWidth: 480 });

        expect(wrapper.get(handle).attributes()).toMatchObject({
            'aria-label': 'sw-experience-studio.detail.canvas.resizeSettings',
            'aria-valuenow': '400',
            'aria-valuemin': '320',
            'aria-valuemax': '640',
        });
        expect(wide.get(handle).attributes('aria-valuemin')).toBe('480');
    });

    /** @characterization */
    it('hands the pointer and the key of the handle to the parent, which changes the width', async () => {
        const wrapper = await createWrapper();

        await wrapper.get(handle).trigger('pointerdown', { clientX: 12 });
        await wrapper.get(handle).trigger('keydown', { key: 'ArrowRight' });

        expect(wrapper.emitted('resize-start')).toHaveLength(1);
        expect((wrapper.emitted('resize-start')?.[0][0] as PointerEvent).type).toBe('pointerdown');
        expect(wrapper.emitted('resize-keydown')).toHaveLength(1);
        expect((wrapper.emitted('resize-keydown')?.[0][0] as KeyboardEvent).key).toBe('ArrowRight');
    });

    /** @characterization */
    it('marks the panel while the merchant drags the handle', async () => {
        const still = await createWrapper();
        const dragged = await createWrapper({ isResizing: true });

        expect(still.classes()).not.toContain('is--resizing');
        expect(dragged.classes()).toContain('is--resizing');
    });
});
