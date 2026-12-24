/**
 * @sw-package checkout
 */
import { mount, type VueWrapper } from '@vue/test-utils';

let mountedWrapper: VueWrapper | undefined;

async function createWrapper() {
    const wrapper = mount(await wrapTestComponent('sw-order-create-options', { sync: true }), {
        props: {
            promotionCodes: [],
            disabledAutoPromotion: false,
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
 * @behavior
 * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
 */
describe('src/module/sw-order/component/sw-order-create-options test order switch', () => {
    afterEach(() => {
        mountedWrapper?.unmount();
        mountedWrapper = undefined;
        Shopware.Store.get('swOrder').$reset();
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
    it('should write the test order switch to the order store', async () => {
        Object.assign(global, { activeAclRoles: ['orders.create_test_orders'] });

        const wrapper = await createWrapper();
        await wrapper.find('.sw-order-create-options__test-order input').setValue(true);

        expect(Shopware.Store.get('swOrder').testOrder).toBe(true);
    });

    /** @characterization */
    it('should show the test order value of the order store', async () => {
        Shopware.Store.get('swOrder').setTestOrder(true);

        const wrapper = await createWrapper();
        const input = wrapper.find('.sw-order-create-options__test-order input').element as HTMLInputElement;

        expect(input.checked).toBe(true);
    });
});
