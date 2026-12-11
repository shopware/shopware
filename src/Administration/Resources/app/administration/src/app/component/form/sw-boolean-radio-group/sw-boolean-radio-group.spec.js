/**
 * @sw-package framework
 */

import { mount } from '@vue/test-utils';
import { allowDeprecation, deprecations } from 'test/_helper_/deprecations';

async function createWrapper(value = true) {
    const wrapper = mount(await wrapTestComponent('sw-boolean-radio-group', { sync: true }), {
        props: {
            value,
            labelOptionTrue: 'Gross',
            labelOptionFalse: 'Net',
        },
        global: {
            stubs: {
                'sw-radio-field': await wrapTestComponent('sw-radio-field', { sync: true }),
                'sw-base-field': await wrapTestComponent('sw-base-field'),
                'sw-field-error': true,
                'sw-help-text': true,
                'sw-inheritance-switch': true,
                'sw-ai-copilot-badge': true,
            },
        },
    });
    await flushPromises();

    return wrapper;
}

describe('src/app/component/form/sw-boolean-radio-group', () => {
    beforeEach(() => {
        allowDeprecation('The component "sw-boolean-radio-group" is deprecated');
    });

    it('should check the option of the current value', async () => {
        const wrapper = await createWrapper(false);
        const inputs = wrapper.findAll('input[type="radio"]');

        expect(wrapper.findAll('label').map((label) => label.text())).toEqual(['Gross', 'Net']);
        expect(inputs.at(0).element.checked).toBe(false);
        expect(inputs.at(1).element.checked).toBe(true);
    });

    it('should emit the picked option as a boolean', async () => {
        const wrapper = await createWrapper(true);

        await wrapper.findAll('input[type="radio"]').at(1).setChecked();

        expect(wrapper.emitted('update:value')).toEqual([[false]]);
    });
});

describe('src/app/component/form/sw-boolean-radio-group deprecation guard', () => {
    it('should report its own deprecation only while the 6.9 major is inactive', async () => {
        await createWrapper();

        expect(deprecations).toHaveTriggered(
            'The component "sw-boolean-radio-group" is deprecated and will be removed in Shopware v6.9.0.0.\n' +
                'Use "mt-radio-group-root" instead.',
        );
    });

    it.activeFeatureFlags(['v6.9.0.0'])('should throw once the 6.9 major is active', async () => {
        await expect(createWrapper()).rejects.toThrow(
            'Tried to access deprecated functionality: The component "sw-boolean-radio-group__wrapped" is deprecated',
        );
    });
});
