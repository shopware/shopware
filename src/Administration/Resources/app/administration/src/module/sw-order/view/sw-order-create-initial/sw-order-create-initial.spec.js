/**
 * @sw-package checkout
 */

import { mount } from '@vue/test-utils';

const responses = global.repositoryFactoryMock.responses;

responses.addResponse({
    method: 'Post',
    url: '/search/customer',
    status: 200,
    response: {
        data: [
            {
                id: '1234',
                attributes: {
                    id: '1234',
                },
                relationships: [],
            },
        ],
    },
});

async function createWrapper(customerId = null) {
    return mount(await wrapTestComponent('sw-order-create-initial', { sync: true }), {
        global: {
            mocks: {
                $route: {
                    query: {
                        customerId: customerId,
                    },
                },
            },
            stubs: {
                'sw-order-create-initial-modal': true,
                'mt-loader': true,
            },
        },
    });
}

describe('src/module/sw-order/view/sw-order-create-initial', () => {
    let wrapper;

    beforeEach(async () => {
        wrapper = await createWrapper();

        Shopware.Store.get('swOrder').$reset();

        await flushPromises();
    });

    afterEach(async () => {
        if (wrapper) {
            await wrapper.unmount();
        }

        await flushPromises();
    });

    it('should not load a customer if no customerId query parameter has been passed', async () => {
        wrapper.vm.customerRepository.get = jest.fn();
        wrapper.vm.createdComponent();
        await flushPromises();

        expect(wrapper.vm.customerRepository.get).not.toHaveBeenCalled();
    });

    it('should not update the state if no customer is found', async () => {
        wrapper = await createWrapper('9876');
        await flushPromises();

        const customer = Shopware.Store.get('swOrder').customer;
        expect(customer).toBeNull();
    });

    /**
     * The create dialog's switch writes to the store, which also outlives a cancelled or saved order.
     * @behavior
     * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
     */
    it.each([
        ['the order list', null],
        ['the customer page', '1234'],
    ])('should start a new order from %s with the test order switch off', async (entry, customerId) => {
        Shopware.Store.get('swOrder').setTestOrder(true);

        wrapper = await createWrapper(customerId);
        await flushPromises();

        expect(Shopware.Store.get('swOrder').testOrder).toBe(false);
    });

    /**
     * The preselected customer was lost when creating an order from the customer view.
     * @regression
     * @see https://github.com/shopware/shopware/pull/4982
     */
    it('should update the state if a customer is found', async () => {
        wrapper = await createWrapper('1234');
        await flushPromises();

        const customer = Shopware.Store.get('swOrder').customer;
        expect(customer).toEqual(
            expect.objectContaining({
                id: '1234',
            }),
        );
    });
});
