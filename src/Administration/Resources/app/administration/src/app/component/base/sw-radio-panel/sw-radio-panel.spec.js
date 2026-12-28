/**
 * @sw-package framework
 */

import { mount } from '@vue/test-utils';
import { allowDeprecation, deprecations } from 'test/_helper_/deprecations';

async function createWrapper(modelValue = 'other') {
    return mount(await wrapTestComponent('sw-radio-panel', { sync: true }), {
        props: {
            value: 'panel',
            modelValue,
            title: 'Panel title',
            description: 'Panel description',
        },
    });
}

describe('src/app/component/base/sw-radio-panel', () => {
    beforeEach(() => {
        allowDeprecation('The component "sw-radio-panel" is deprecated');
    });

    it('should show its title and description', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.get('.sw-radio-panel__title').text()).toBe('Panel title');
        expect(wrapper.get('.sw-radio-panel__description').text()).toBe('Panel description');
    });

    it('should be checked when the model holds its value', async () => {
        const wrapper = await createWrapper('panel');

        expect(wrapper.get('input').element.checked).toBe(true);
    });

    it('should emit its value when it is picked', async () => {
        const wrapper = await createWrapper();

        await wrapper.get('input').setChecked();

        expect(wrapper.emitted('update:modelValue')).toEqual([['panel']]);
    });
});

describe('src/app/component/base/sw-radio-panel deprecation guard', () => {
    it('should report the deprecation while the 6.9 major is inactive', async () => {
        await createWrapper();

        expect(deprecations).toHaveTriggered(
            'The component "sw-radio-panel" is deprecated and will be removed in Shopware v6.9.0.0.\n' +
                'Use "mt-radio-group-card-item" instead.',
        );
    });

    it.activeFeatureFlags(['v6.9.0.0'])('should throw once the 6.9 major is active', async () => {
        await expect(createWrapper()).rejects.toThrow(
            'Tried to access deprecated functionality: The component "sw-radio-panel__wrapped" is deprecated',
        );
    });
});
