/**
 * @sw-package framework
 */

import { mount } from '@vue/test-utils';
import 'src/app/component/form/field-base/sw-base-field';
import 'src/app/component/form/sw-radio-field';
import { allowDeprecation, deprecations } from 'test/_helper_/deprecations';

const createWrapper = async () => {
    const baseComponent = {
        template: `
            <sw-radio-field :options="options" v-model:value="currentValue" :block="block" :description="description">
                <template #custom-field-1="{ option, disabled, checked }">
                    <input id="custom-slot" type="text" :disabled="disabled || !checked">
                    <p>Custom slot</p>
                </template>
            </sw-radio-field>
        `,

        data() {
            return {
                options: [
                    { value: 1, name: 'option 1' },
                    { value: 2, name: 'option 2' },
                    { value: 3, name: 'option 3' },
                ],
                currentValue: 1,
                block: false,
                description: null,
            };
        },
    };

    const wrapper = mount(baseComponent, {
        global: {
            stubs: {
                'sw-radio-field': await wrapTestComponent('sw-radio-field', {
                    sync: true,
                }),
                'sw-base-field': await wrapTestComponent('sw-base-field'),
                'sw-field-error': {
                    template: '<div></div>',
                },
                'sw-help-text': true,
                'sw-inheritance-switch': true,
                'sw-ai-copilot-badge': true,
            },
        },
    });

    await flushPromises();

    return wrapper;
};

describe('components/form/sw-radio-field', () => {
    beforeEach(() => {
        allowDeprecation('The component "sw-radio-field" is deprecated');
    });

    it('should renders correctly with children slot', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.find('[id="custom-slot"]').exists()).toBe(true);
        expect(wrapper.find('p').wrapperElement).toHaveTextContent('Custom slot');
    });

    it('should render number of children equal to option props', async () => {
        const wrapper = await createWrapper();

        const radioInputs = wrapper.findAll('.sw-field__radio-option');
        expect(radioInputs).toHaveLength(3);
    });

    it('should pass slot scoped to children slot correctly', async () => {
        const wrapper = await createWrapper();
        const customSlot = wrapper.find('#custom-slot');

        await wrapper.setData({ currentValue: 1 });
        await flushPromises();

        expect(customSlot.wrapperElement).toBeEnabled();

        await wrapper.setData({ currentValue: 2 });
        await flushPromises();

        expect(customSlot.wrapperElement).toBeDisabled();
    });

    it('should render description block', async () => {
        const wrapper = await createWrapper();

        let description = wrapper.find('.sw-field__radio-description');
        expect(description.exists()).toBe(false);

        await wrapper.setData({ description: 'Lorem ipsum' });

        description = wrapper.find('.sw-field__radio-description');
        expect(description.exists()).toBe(true);
    });

    it('should render description of options', async () => {
        const wrapper = await createWrapper();

        let optionDescription = wrapper.find('.sw-field__radio-option-description');
        expect(optionDescription.exists()).toBe(false);

        await wrapper.setData({
            options: [
                { value: 1, name: 'option 1', description: 'option 1' },
                { value: 2, name: 'option 2', description: 'option 2' },
                { value: 3, name: 'option 3', description: 'option 3' },
            ],
        });

        optionDescription = wrapper.find('.sw-field__radio-option-description');
        expect(optionDescription.exists()).toBe(true);
    });

    it('should show the label from the property', async () => {
        const wrapper = mount(await wrapTestComponent('sw-radio-field', { sync: true }), {
            props: {
                label: 'Label from prop',
            },
            global: {
                stubs: {
                    'sw-base-field': await wrapTestComponent('sw-base-field'),
                    'sw-field-error': {
                        template: '<div></div>',
                    },
                    'sw-help-text': true,
                    'sw-inheritance-switch': true,
                    'sw-ai-copilot-badge': true,
                },
            },
        });

        await flushPromises();

        expect(wrapper.find('label').text()).toBe('Label from prop');
    });

    it('should show the value from the label slot', async () => {
        const wrapper = mount(await wrapTestComponent('sw-radio-field', { sync: true }), {
            props: {
                label: 'Label from prop',
            },
            global: {
                stubs: {
                    'sw-base-field': await wrapTestComponent('sw-base-field'),
                    'sw-field-error': {
                        template: '<div></div>',
                    },
                    'sw-help-text': true,
                    'sw-inheritance-switch': true,
                    'sw-ai-copilot-badge': true,
                },
            },
            slots: {
                label: '<template>Label from slot</template>',
            },
        });

        await flushPromises();

        expect(wrapper.find('label').text()).toBe('Label from slot');
    });
});

describe('components/form/sw-radio-field deprecation guard', () => {
    it('should report the deprecation while the 6.9 major is inactive', async () => {
        await createWrapper();

        expect(deprecations).toHaveTriggered(
            'The component "sw-radio-field" is deprecated and will be removed in Shopware v6.9.0.0.\n' +
                'Use "mt-radio-group-root" instead.',
        );
    });

    it.activeFeatureFlags(['v6.9.0.0'])('should throw once the 6.9 major is active', async () => {
        await expect(createWrapper()).rejects.toThrow(
            'Tried to access deprecated functionality: The component "sw-radio-field__wrapped" is deprecated',
        );
    });
});
