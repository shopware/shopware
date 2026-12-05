/**
 * @sw-package checkout
 */
import { mount, type VueWrapper } from '@vue/test-utils';

let mountedWrapper: VueWrapper | undefined;

async function createWrapper(testOrder = false) {
    const wrapper = mount(await wrapTestComponent('sw-order-create-options', { sync: true }), {
        props: {
            promotionCodes: [],
            disabledAutoPromotion: false,
            testOrder,
            context: {
                languageId: 'english',
                billingAddressId: '1',
                shippingAddressId: '2',
            },
        },
        global: {
            stubs: {
                'sw-container': {
                    template: '<div class="sw-container"><slot></slot></div>',
                },
                'sw-entity-single-select': true,
                'sw-multi-tag-select': true,
                'sw-order-customer-address-select': true,
                'mt-number-field': true,
            },
        },
    });

    mountedWrapper = wrapper;

    return wrapper;
}

/**
 * The create order screen gets a "test order" toggle that needs its own permission.
 * @behavior
 * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
 */
describe('src/module/sw-order/component/sw-order-create-options test order switch', () => {
    afterEach(() => {
        mountedWrapper?.unmount();
        mountedWrapper = undefined;
        Object.assign(global, { activeAclRoles: [] });
    });

    /** @behavior */
    it('should disable the test order switch without the permission to create test orders', async () => {
        const wrapper = await createWrapper();
        const testOrderSwitch = wrapper.find('.sw-order-create-options__test-order');

        expect(testOrderSwitch.find('input').attributes('disabled')).toBeDefined();
        expect(testOrderSwitch.attributes('tooltip-mock-message')).toBe('sw-privileges.tooltip.warning');
        expect(testOrderSwitch.attributes('tooltip-mock-disabled')).toBe('false');
    });

    /** @behavior */
    it('should enable the test order switch with the permission to create test orders', async () => {
        Object.assign(global, { activeAclRoles: ['orders.create_test_orders'] });

        const wrapper = await createWrapper();
        const testOrderSwitch = wrapper.find('.sw-order-create-options__test-order');

        expect(testOrderSwitch.find('input').attributes('disabled')).toBeUndefined();
        expect(testOrderSwitch.attributes('tooltip-mock-disabled')).toBe('true');
    });

    /** @behavior */
    it('should emit the new value when toggling the test order switch', async () => {
        Object.assign(global, { activeAclRoles: ['orders.create_test_orders'] });

        const wrapper = await createWrapper();
        await wrapper.find('.sw-order-create-options__test-order input').setValue(true);

        expect(wrapper.emitted('test-order-toggle')).toEqual([[true]]);
    });

    /** @characterization */
    it('should show the test order value it receives', async () => {
        Object.assign(global, { activeAclRoles: ['orders.create_test_orders'] });

        const wrapper = await createWrapper(true);
        const input = wrapper.find('.sw-order-create-options__test-order input').element as HTMLInputElement;

        expect(input.checked).toBe(true);
    });
});
