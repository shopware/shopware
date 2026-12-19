/**
 * @sw-package checkout
 */
import { mount, type VueWrapper } from '@vue/test-utils';
import { allowDeprecation } from 'test/_helper_/deprecations';

type ListFilter = {
    name: string;
    property: string;
    type?: string;
};

const openState = {
    technicalName: 'open',
    name: 'Open',
    translated: { name: 'Open' },
};

function createOrder(orderNumber: string, isTest: boolean): Record<string, unknown> {
    const address = {
        street: 'Main street 1',
        zipcode: '12345',
        city: 'Berlin',
    };

    return {
        id: `order-${orderNumber}`,
        orderNumber,
        isTest,
        orderCustomer: { customerId: 'customer-id' },
        currency: { isoCode: 'EUR' },
        stateMachineState: openState,
        salesChannel: { name: 'Storefront' },
        primaryOrderTransaction: { stateMachineState: openState },
        primaryOrderDelivery: {
            stateMachineState: openState,
            shippingOrderAddress: address,
        },
        billingAddress: address,
        addresses: [address],
        deliveries: [{ stateMachineState: openState }],
    };
}

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- registers a test double, not a feature
Shopware.Service().register('filterService', () => {
    return {
        mergeWithStoredFilters: (storeKey: string, criteria: unknown) => criteria,
    };
});

let mountedWrapper: VueWrapper | undefined;

async function createWrapper() {
    const wrapper = mount(await wrapTestComponent('sw-order-list', { sync: true }), {
        global: {
            stubs: {
                'sw-page': {
                    template: `
                        <div class="sw-page">
                            <slot name="content"></slot>
                            <slot name="sidebar"></slot>
                        </div>
                    `,
                },
                'sw-sidebar': {
                    template: '<div class="sw-sidebar"><slot></slot></div>',
                },
                'sw-sidebar-filter-panel': {
                    name: 'SwSidebarFilterPanelStub',
                    props: [
                        'filters',
                        'defaults',
                        'storeKey',
                    ],
                    template: '<div class="sw-sidebar-filter-panel"></div>',
                },
                'sw-label': {
                    template: '<span class="sw-label"><slot></slot></span>',
                },
                'sw-data-grid': await wrapTestComponent('sw-data-grid', { sync: true }),
                'router-link': {
                    template: '<a><slot></slot></a>',
                },
                'sw-sidebar-item': true,
                'sw-context-button': true,
                'sw-context-menu-item': true,
                'sw-pagination': true,
                'sw-data-grid-settings': true,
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
                    getStyle: () => ({ colorCode: '#ffffff' }),
                },
                repositoryFactory: {
                    create: () => ({ search: () => Promise.resolve([]) }),
                },
                filterFactory: {
                    create: (entityName: string, filters: Record<string, Omit<ListFilter, 'name'>>) => {
                        return Object.entries(filters).map(([name, filter]) => ({ ...filter, name }));
                    },
                },
                searchRankingService: {
                    getSearchFieldsByEntity: () => Promise.resolve({}),
                    buildSearchQueriesForEntity: (searchFields: unknown, term: string, criteria: unknown) => criteria,
                    isValidTerm: (term: string) => term?.trim().length >= 1,
                },
            },
            mocks: {
                $route: {
                    meta: {
                        $module: {
                            icon: 'regular-content',
                        },
                    },
                },
            },
        },
    });

    mountedWrapper = wrapper;

    return wrapper;
}

/**
 * The order list shows a badge on test orders by default and offers a filter to hide them.
 * @behavior
 * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
 */
describe('src/module/sw-order/page/sw-order-list test orders', () => {
    beforeEach(() => {
        allowDeprecation('sw-order-list.getDelivery() is deprecated');
        allowDeprecation('sw-order-list.transaction() is deprecated');
        allowDeprecation('sw-order-list.getTransactionState() is deprecated');
        allowDeprecation('sw-order-list.getDeliveryState() is deprecated');
    });

    afterEach(() => {
        mountedWrapper?.unmount();
        mountedWrapper = undefined;
    });

    /** @behavior */
    it('should mark test orders with a badge next to the order number', async () => {
        const wrapper = await createWrapper();
        await wrapper.setData({
            orders: [
                createOrder('10000', true),
                createOrder('10001', false),
            ],
            total: 2,
        });

        const testOrderLabel = wrapper.find('.sw-data-grid__row--0 .sw-order-list__test-order-label');

        expect(testOrderLabel.exists()).toBe(true);
        expect(testOrderLabel.text()).toBe('sw-order.list.labelTestOrder');
        expect(wrapper.find('.sw-data-grid__row--1 .sw-order-list__test-order-label').exists()).toBe(false);
    });

    /** @behavior */
    it('should offer the order type filter on the test order flag by default', async () => {
        const wrapper = await createWrapper();
        const filterPanel = wrapper.findComponent({ name: 'SwSidebarFilterPanelStub' });
        const filters = filterPanel.props('filters') as ListFilter[];

        expect(filters.find((filter) => filter.name === 'test-order-filter')).toEqual(
            expect.objectContaining({
                property: 'isTest',
                type: 'multi-select-filter',
                options: [
                    { label: 'sw-order.filters.testOrderFilter.optionRealOrders', value: false },
                    { label: 'sw-order.filters.testOrderFilter.optionTestOrders', value: true },
                ],
            }),
        );
        expect(filterPanel.props('defaults')).toContain('test-order-filter');
    });
});
