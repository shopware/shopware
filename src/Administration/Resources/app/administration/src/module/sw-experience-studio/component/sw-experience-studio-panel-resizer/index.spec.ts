import { mount } from '@vue/test-utils';

async function createWrapper(props: Record<string, unknown> = {}) {
    return mount(await wrapTestComponent('sw-experience-studio-panel-resizer', { sync: true }), {
        props: { label: 'Resize the settings', width: 400, minWidth: 320, maxWidth: 640, ...props },
    });
}

describe('src/module/sw-experience-studio/component/sw-experience-studio-panel-resizer', () => {
    /** @characterization */
    it('tells screen readers which panel it resizes, the width and the limits of the width', async () => {
        const wrapper = await createWrapper();
        const handle = wrapper.get('[role="separator"]');

        expect(handle.attributes()).toMatchObject({
            'aria-orientation': 'vertical',
            'aria-label': 'Resize the settings',
            'aria-valuenow': '400',
            'aria-valuemin': '320',
            'aria-valuemax': '640',
        });
    });

    /** @characterization */
    it('can be reached with the keyboard', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.get('[role="separator"]').attributes('tabindex')).toBe('0');
    });

    /** @characterization */
    it('hands the pointer and the key to the parent, which changes the width', async () => {
        const wrapper = await createWrapper();
        const handle = wrapper.get('[role="separator"]');

        await handle.trigger('pointerdown', { clientX: 12 });
        await handle.trigger('keydown', { key: 'ArrowLeft' });

        expect(wrapper.emitted('resize-start')).toHaveLength(1);
        expect((wrapper.emitted('resize-start')?.[0][0] as PointerEvent).type).toBe('pointerdown');
        expect(wrapper.emitted('resize-keydown')).toHaveLength(1);
        expect((wrapper.emitted('resize-keydown')?.[0][0] as KeyboardEvent).key).toBe('ArrowLeft');
    });
});
