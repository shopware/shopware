import { mount } from '@vue/test-utils';
import { tooltipWithPosition } from './index.spec/tooltip-with-position';

async function createWrapper(props: Record<string, unknown> = {}) {
    return mount(await wrapTestComponent('sw-experience-studio-icon-button', { sync: true }), {
        props: { icon: 'regular-times', label: 'Close', ...props },
        global: { directives: { tooltip: tooltipWithPosition } },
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
    it('opens its tooltip above the button, or below it when the parent asks for that', async () => {
        const above = await createWrapper();
        const below = await createWrapper({ tooltipPosition: 'bottom' });

        expect(above.get('button').attributes('tooltip-mock-position')).toBe('top');
        expect(below.get('button').attributes('tooltip-mock-position')).toBe('bottom');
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
