/**
 * @sw-package checkout
 */
import { mount } from '@vue/test-utils';
import Criteria from 'src/core/data/criteria.data';
import { deprecations } from 'test/_helper_/deprecations';

function stateOf(name) {
    return { technicalName: name.toLowerCase(), name, translated: { name } };
}

/**
 * An order whose primary delivery and transaction show the `Primary …` values and whose other deliveries and
 * transactions show the `Fallback …` values.
 */
function createOrder({ primaryOrderDelivery, primaryOrderTransaction } = {}) {
    return {
        id: 'order-1',
        orderNumber: '10000',
        orderCustomer: { customerId: 'customer-1', firstName: 'Ada', lastName: 'Lovelace' },
        currency: { isoCode: 'EUR' },
        stateMachineState: stateOf('Open'),
        billingAddress: { street: 'Billing Street 1', zipcode: '11111', city: 'Billing City' },
        primaryOrderDelivery:
            primaryOrderDelivery === undefined
                ? {
                      stateMachineState: stateOf('Primary Shipped'),
                      shippingOrderAddress: { street: 'Primary Street 1', zipcode: '22222', city: 'Primary City' },
                  }
                : primaryOrderDelivery,
        primaryOrderTransaction:
            primaryOrderTransaction === undefined ? { stateMachineState: stateOf('Primary Paid') } : primaryOrderTransaction,
        deliveries: [
            {
                stateMachineState: stateOf('Fallback Shipped'),
                shippingOrderAddress: { street: 'Fallback Street 1', zipcode: '33333', city: 'Fallback City' },
            },
        ],
        transactions: [{ stateMachineState: stateOf('Fallback Paid') }],
        documents: [],
    };
}

async function createWrapper() {
    const wrapper = mount(await wrapTestComponent('sw-order-list', { sync: true }), {
        global: {
            stubs: {
                'sw-page': {
                    template: '<div><slot name="content"></slot><slot name="sidebar"></slot></div>',
                },
                'sw-data-grid': await wrapTestComponent('sw-data-grid', { sync: true }),
                'sw-sidebar': { template: '<div><slot></slot></div>' },
                'sw-sidebar-filter-panel': {
                    name: 'sw-sidebar-filter-panel',
                    emits: ['criteria-changed'],
                    template: '<div class="sw-sidebar-filter-panel"></div>',
                },
                'sw-sidebar-item': true,
                'sw-label': true,
                'sw-context-button': true,
                'sw-context-menu-item': true,
                'sw-pagination': true,
                'sw-data-grid-settings': true,
                'router-link': { template: '<a><slot></slot></a>' },
                'sw-checkbox-field': true,
                'sw-data-grid-skeleton': true,
                'sw-time-ago': true,
                'sw-color-badge': true,
                'sw-search-bar': true,
                'sw-language-switch': true,
                'sw-bulk-edit-modal': true,
                'sw-data-grid-column-boolean': true,
                'sw-data-grid-inline-edit': true,
                'sw-provide': { template: '<slot/>', inheritAttrs: false },
            },
            provide: {
                stateStyleDataProviderService: {
                    getStyle: () => ({ colorCode: '#000' }),
                },
                repositoryFactory: {
                    create: () => ({ search: () => Promise.resolve([]) }),
                },
                filterFactory: { create: () => [] },
                filterService: {
                    mergeWithStoredFilters: (storeKey, criteria) => criteria,
                },
                searchRankingService: {
                    getSearchFieldsByEntity: () => Promise.resolve({}),
                    buildSearchQueriesForEntity: (searchFields, term, criteria) => criteria,
                    isValidTerm: () => false,
                },
            },
            mocks: {
                $route: { query: {}, meta: { $module: { icon: 'regular-content' } } },
            },
        },
    });
    await flushPromises();

    return wrapper;
}

/**
 * Lets the listing show `order` without loading it.
 */
async function showOrder(wrapper, order) {
    await wrapper.setData({ orders: [order], total: 1 });
}

/**
 * The criteria the listing applies after the filter sidebar changed.
 */
async function changeFilterCriteria(wrapper, criteria) {
    wrapper.getComponent({ name: 'sw-sidebar-filter-panel' }).vm.$emit('criteria-changed', criteria);
    await flushPromises();

    // eslint-disable-next-line sw-test-rules/no-vm-access -- the applied filters are not rendered
    return wrapper.vm.filterCriteria;
}

describe('src/module/sw-order/page/sw-order-list columns and filters', () => {
    afterEach(() => {
        Shopware.Component.getOverrideRegistry().delete('sw-order-list');
    });

    it('shows the primary delivery and transaction of an order', async () => {
        const wrapper = await createWrapper();
        await showOrder(wrapper, createOrder());

        expect(wrapper.text()).toContain('Primary Street 1');
        expect(wrapper.text()).toContain('Primary Shipped');
        expect(wrapper.text()).toContain('Primary Paid');
        expect(wrapper.text()).not.toContain('Fallback');
    });

    it('applies the criteria of the filter sidebar', async () => {
        const wrapper = await createWrapper();
        const filter = Criteria.equals('orderNumber', '10000');

        expect(await changeFilterCriteria(wrapper, [filter])).toEqual([filter]);
    });

    it.activeFeatureFlags(['v6.8.0.0'])('does not fall back to other deliveries and transactions', async () => {
        const wrapper = await createWrapper();
        await showOrder(wrapper, createOrder({ primaryOrderDelivery: null, primaryOrderTransaction: null }));

        expect(wrapper.text()).toContain('10000');
        expect(wrapper.text()).not.toContain('Fallback');
    });

    describe('core use of the deprecated members', () => {
        // @deprecated tag:v6.8.0 - Test will be removed together with `getDeliveryAddress`, `getDeliveryState` and `getTransactionState`.
        it.deprecated('v6.8.0.0')('applies overrides of the deprecated members without reporting them', async () => {
            Shopware.Component.override('sw-order-list', {
                methods: {
                    getDeliveryAddress() {
                        return { street: 'Override Street 1', zipcode: '44444', city: 'Override City' };
                    },
                    getDeliveryState() {
                        return stateOf('Override Shipped');
                    },
                    getTransactionState() {
                        return stateOf('Override Paid');
                    },
                },
            });
            const wrapper = await createWrapper();
            await showOrder(wrapper, createOrder());

            expect(wrapper.text()).toContain('Override Street 1');
            expect(wrapper.text()).toContain('Override Shipped');
            expect(wrapper.text()).toContain('Override Paid');
            expect(deprecations).not.toHaveTriggered('sw-order-list.');
        });

        // @deprecated tag:v6.8.0 - Test will be removed together with `updateCriteria`.
        /** @characterization */
        it.deprecated('v6.8.0.0')(
            'passes the criteria of the filter sidebar to an override of updateCriteria without reporting',
            async () => {
                const updateCriteria = jest.fn();
                Shopware.Component.override('sw-order-list', {
                    methods: {
                        updateCriteria(criteria) {
                            updateCriteria(criteria);
                            return this.$super('updateCriteria', criteria);
                        },
                    },
                });
                const wrapper = await createWrapper();
                const filter = Criteria.equals('orderNumber', '10000');

                expect(await changeFilterCriteria(wrapper, [filter])).toEqual([filter]);
                expect(updateCriteria).toHaveBeenCalledWith([filter]);
                expect(deprecations).not.toHaveTriggered('sw-order-list.updateCriteria() is deprecated');
            },
        );

        // @deprecated tag:v6.8.0 - Test will be removed together with the fallback of `getDelivery` and `transaction`.
        it.deprecated('v6.8.0.0')('falls back to the other deliveries and transactions without reporting', async () => {
            const wrapper = await createWrapper();
            await showOrder(wrapper, createOrder({ primaryOrderDelivery: null, primaryOrderTransaction: null }));

            expect(wrapper.text()).toContain('Fallback Street 1');
            expect(wrapper.text()).toContain('Fallback Shipped');
            expect(wrapper.text()).toContain('Fallback Paid');
            expect(deprecations).not.toHaveTriggered('sw-order-list.');
        });
    });
});
