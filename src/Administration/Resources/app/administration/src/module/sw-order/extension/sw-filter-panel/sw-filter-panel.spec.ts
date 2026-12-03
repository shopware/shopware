/**
 * @sw-package checkout
 */
import { mount, type VueWrapper } from '@vue/test-utils';
import selectMtSelectOptionByText from 'test/_helper_/select-mt-select-by-text';
import './index';

type StoredFilters = Record<string, { value: unknown; criteria: unknown[] | null }>;

let storedFilters: StoredFilters = {};
const saveFilters = jest.fn((storeKey: string, filters: StoredFilters) => Promise.resolve(filters));

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- registers a test double, not a feature
Shopware.Service().register('filterService', () => {
    return {
        getStoredFilters: () => Promise.resolve(storedFilters),
        saveFilters,
    };
});

let mountedWrapper: VueWrapper | undefined;

const orderTypeFilter = {
    name: 'test-order-filter',
    property: 'isTest',
    type: 'test-order-filter',
    label: 'Order type',
};

async function createWrapper(filters: Record<string, string>[] = [orderTypeFilter]) {
    const wrapper = mount(await wrapTestComponent('sw-filter-panel', { sync: true }), {
        attachTo: document.body,
        props: {
            filters,
            defaults: filters.map((filter) => filter.name),
            storeKey: 'grid.filter.order',
        },
        global: {
            stubs: {
                'sw-order-test-order-filter': await wrapTestComponent('sw-order-test-order-filter', { sync: true }),
                'sw-base-filter': await wrapTestComponent('sw-base-filter', { sync: true }),
                'sw-boolean-filter': true,
                'sw-existence-filter': true,
                'sw-multi-select-filter': true,
                'sw-date-filter': true,
                'sw-string-filter': true,
                'sw-number-filter': true,
                'sw-highlight-text': true,
                'sw-select-result': true,
            },
            provide: {
                repositoryFactory: {
                    create: () => ({}),
                },
            },
        },
    });

    mountedWrapper = wrapper;
    await flushPromises();

    return wrapper;
}

/**
 * The order list offers a filter that hides test orders.
 * @behavior
 * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
 */
describe('src/module/sw-order/extension/sw-filter-panel', () => {
    beforeEach(() => {
        storedFilters = {};
        saveFilters.mockClear();
    });

    afterEach(() => {
        mountedWrapper?.unmount();
        mountedWrapper = undefined;
    });

    /** @behavior */
    it('should store the order type selection like the other filters', async () => {
        const wrapper = await createWrapper();

        await selectMtSelectOptionByText(wrapper, 'sw-order.filters.testOrderFilter.optionRealOrders');
        await flushPromises();

        const expectedCriteria = [{ type: 'equals', field: 'isTest', value: false }];

        expect(saveFilters).toHaveBeenCalledWith('grid.filter.order', {
            'test-order-filter': { value: 'false', criteria: expectedCriteria },
        });
        expect(wrapper.emitted('criteria-changed')).toEqual([[expectedCriteria]]);
    });

    /** @characterization */
    it('should restore a stored order type selection', async () => {
        storedFilters = {
            'test-order-filter': {
                value: 'false',
                criteria: [{ type: 'equals', field: 'isTest', value: false }],
            },
        };

        const wrapper = await createWrapper();
        const renderedFilter = wrapper.findComponent('.sw-order-test-order-filter');

        expect(renderedFilter.findComponent({ name: 'MtSelect' }).props('modelValue')).toBe('false');
        expect(renderedFilter.find('.sw-base-filter__reset').exists()).toBe(true);
    });

    /** @characterization */
    it('should keep rendering the filter types of the panel next to the order type filter', async () => {
        const wrapper = await createWrapper([
            orderTypeFilter,
            {
                name: 'active-filter',
                property: 'active',
                type: 'boolean-filter',
                label: 'Active',
            },
        ]);

        expect(wrapper.findAll('.sw-filter-panel__item')).toHaveLength(2);
        expect(wrapper.find('#test-order-filter .sw-order-test-order-filter').exists()).toBe(true);
        expect(wrapper.find('#active-filter sw-boolean-filter-stub').exists()).toBe(true);
        expect(wrapper.find('#active-filter .sw-order-test-order-filter').exists()).toBe(false);
    });
});
