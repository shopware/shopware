/**
 * @sw-package checkout
 */
import { mount } from '@vue/test-utils';

async function createWrapper() {
    return mount(await wrapTestComponent('sw-promotion-v2-wizard-discount-selection', { sync: true }), {
        props: {
            isActive: true,
        },
        global: {
            provide: {
                swWizardPageAdd: () => {},
                swWizardPageRemove: () => {},
            },
            stubs: {
                'sw-promotion-v2-wizard-description': { template: '<p><slot /></p>' },
            },
        },
    });
}

describe('src/module/sw-promotion-v2/component/discount/sw-promotion-v2-wizard-discount-selection', () => {
    /** @characterization */
    it('should report the chosen discount type', async () => {
        const wrapper = await createWrapper();

        const options = wrapper.findAll<HTMLInputElement>('input[type="radio"]');
        expect(options).toHaveLength(3);
        expect(options.at(0)?.element.checked).toBe(true);

        const buyXGetY = wrapper.get('#sw-promotion-v2-wizard-discount-selection__option-1');
        await buyXGetY.trigger('click');
        await buyXGetY.trigger('change');

        expect(wrapper.emitted('change-selection')).toEqual([['buy-x-get-y']]);
    });
});
