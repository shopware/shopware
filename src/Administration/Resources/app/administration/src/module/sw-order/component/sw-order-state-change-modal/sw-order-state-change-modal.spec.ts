/**
 * @sw-package checkout
 */
import { mount } from '@vue/test-utils';

async function createWrapper() {
    return mount(await wrapTestComponent('sw-order-state-change-modal', { sync: true }), {
        props: {
            order: {},
            isLoading: false,
            technicalName: 'order',
        },
        global: {
            stubs: {
                'sw-modal': {
                    props: [
                        'title',
                        'variant',
                    ],
                    template: '<div class="sw-modal-stub" :data-variant="variant"><slot /></div>',
                },
                'sw-order-state-change-modal-attach-documents': true,
            },
        },
    });
}

describe('src/module/sw-order/component/sw-order-state-change-modal', () => {
    /**
     * The modal was too narrow for the documents list and needed scrolling on wide screens.
     * @regression
     * @see https://github.com/shopware/shopware/issues/23626
     */
    it('should open the modal in the large variant', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.get('.sw-modal-stub').attributes('data-variant')).toBe('large');
    });
});
