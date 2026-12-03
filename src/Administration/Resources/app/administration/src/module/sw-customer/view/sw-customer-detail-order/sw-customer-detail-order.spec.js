import { mount } from '@vue/test-utils';
import EntityCollection from 'src/core/data/entity-collection.data';

/**
 * @sw-package checkout
 */

const orderFixture = [
    {
        orderNumber: '10062',
        id: '1234',
        taxStatus: 'net',
        amountNet: 80,
        amountTotal: 100,
        orderDate: '2022-05-17T00:00:00.000+00:00',
    },
];

function getOrderCollection(collection = []) {
    return new EntityCollection('/order', 'order', null, { isShopwareContext: true }, collection, collection.length, null);
}

async function createWrapper(orderData = [], stubs = {}) {
    return mount(await wrapTestComponent('sw-customer-detail-order', { sync: true }), {
        global: {
            provide: {
                repositoryFactory: {
                    create: () => {
                        return {
                            search: () => {
                                const response = getOrderCollection(orderData);
                                response.total = orderData.length;
                                return Promise.resolve(response);
                            },
                        };
                    },
                },
            },

            stubs: {
                'mt-card': {
                    template: `<div class="mt-card">
                    <slot name="toolbar"></slot>
                    <slot name="grid"></slot>
                    <slot></slot>
                </div>`,
                },
                'sw-card-filter': {
                    template: '<div class="sw-card-filter"><slot name="filter"></slot></div>',
                },
                'sw-entity-listing': true,
                'router-link': true,
                'sw-time-ago': true,
                'sw-context-menu-item': true,
                ...stubs,
            },
        },

        props: {
            customerEditMode: false,
            customer: {
                id: '1234',
            },
        },
    });
}

describe('module/sw-customer/view/sw-customer-detail-order.spec.js', () => {
    let wrapper;

    beforeEach(async () => {
        wrapper = await createWrapper();
    });

    it('should show empty state', async () => {
        const emptyState = wrapper.find('.mt-empty-state');
        const cardFilter = wrapper.find('.sw-card-filter');

        expect(emptyState.exists()).toBeTruthy();
        expect(cardFilter.exists()).toBeFalsy();
    });

    it('should show order list', async () => {
        wrapper = await createWrapper(orderFixture);
        await flushPromises();

        const cardFilter = wrapper.find('.sw-card-filter');
        const orderList = wrapper.find('sw-entity-listing-stub');

        expect(cardFilter.exists()).toBeTruthy();
        expect(orderList.exists()).toBeTruthy();
    });

    /** @characterization */
    it('should mark test orders with a label next to the order number', async () => {
        wrapper = await createWrapper(
            [
                { ...orderFixture[0], id: 'live-order', orderNumber: '10062', isTest: false },
                { ...orderFixture[0], id: 'test-order', orderNumber: '10063', isTest: true },
            ],
            {
                'sw-entity-listing': {
                    props: ['dataSource'],
                    template: `<div>
                        <div v-for="item in dataSource" :key="item.id" class="order-row">
                            <slot name="column-orderNumber" v-bind="{ item }"></slot>
                        </div>
                    </div>`,
                },
                'mt-link': { template: '<a><slot></slot></a>' },
                'sw-label': { template: '<span><slot></slot></span>' },
            },
        );
        await flushPromises();

        const rows = wrapper.findAll('.order-row');

        expect(rows).toHaveLength(2);
        expect(rows[0].find('.sw-customer-detail-order__test-order-label').exists()).toBe(false);
        expect(rows[1].find('.sw-customer-detail-order__test-order-label').text()).toBe(
            'sw-customer.detailOrder.labelTestOrder',
        );
    });
});
