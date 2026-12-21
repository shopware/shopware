import { mount } from '@vue/test-utils';

async function createWrapper(props: Record<string, unknown> = {}) {
    return mount(await wrapTestComponent('sw-experience-studio-icon-button', { sync: true }), {
        props: { icon: 'regular-times', label: 'Close', ...props },
    });
}

describe('src/module/sw-experience-studio/component/sw-experience-studio-icon-button', () => {
    /** @characterization */
    it('names the button and explains it in a tooltip with its label', async () => {
        const wrapper = await createWrapper();
        const button = wrapper.get('button');

        expect(button.attributes('type')).toBe('button');
        expect(button.attributes('aria-label')).toBe('Close');
        expect(button.attributes('tooltip-mock-message')).toBe('Close');
        expect(button.attributes('title')).toBeUndefined();
    });

    /** @characterization */
    it('reports a pressed state only for a toggle', async () => {
        const action = await createWrapper();
        const pressed = await createWrapper({ pressed: true });
        const released = await createWrapper({ pressed: false });

        expect(action.get('button').attributes('aria-pressed')).toBeUndefined();
        expect(pressed.get('button').attributes('aria-pressed')).toBe('true');
        expect(released.get('button').attributes('aria-pressed')).toBe('false');
    });

    /** @characterization */
    it('emits a click only while it is enabled', async () => {
        const enabled = await createWrapper();
        const disabled = await createWrapper({ disabled: true });

        await enabled.get('button').trigger('click');
        await disabled.get('button').trigger('click');

        expect(enabled.emitted('click')).toHaveLength(1);
        expect(disabled.get('button').attributes('disabled')).toBeDefined();
        expect(disabled.emitted('click')).toBeUndefined();
    });
});
