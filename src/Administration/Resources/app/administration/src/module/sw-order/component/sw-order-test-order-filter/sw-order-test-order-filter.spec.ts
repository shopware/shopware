/**
 * @sw-package checkout
 */
import { mount, type VueWrapper } from '@vue/test-utils';
import selectMtSelectOptionByText from 'test/_helper_/select-mt-select-by-text';

let mountedWrapper: VueWrapper | undefined;

async function createWrapper(value: 'true' | 'false' | null = null) {
    const wrapper = mount(await wrapTestComponent('sw-order-test-order-filter', { sync: true }), {
        attachTo: document.body,
        props: {
            filter: {
                name: 'test-order-filter',
                property: 'isTest',
                label: 'Order type',
                value,
            },
            active: value !== null,
        },
        global: {
            stubs: {
                'sw-base-filter': await wrapTestComponent('sw-base-filter', { sync: true }),
            },
        },
    });

    mountedWrapper = wrapper;

    return wrapper;
}

/**
 * The order list marks test orders and lets the merchant hide them with a filter.
 * @behavior
 * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
 */
describe('src/module/sw-order/component/sw-order-test-order-filter', () => {
    afterEach(() => {
        mountedWrapper?.unmount();
        mountedWrapper = undefined;
    });

    /** @behavior */
    it('should filter for real orders only', async () => {
        const wrapper = await createWrapper();

        await selectMtSelectOptionByText(wrapper, 'sw-order.filters.testOrderFilter.optionRealOrders');

        expect(wrapper.emitted('filter-update')).toEqual([
            [
                'test-order-filter',
                [{ type: 'equals', field: 'isTest', value: false }],
                'false',
            ],
        ]);
    });

    /** @characterization */
    it('should filter for test orders only', async () => {
        const wrapper = await createWrapper();

        await selectMtSelectOptionByText(wrapper, 'sw-order.filters.testOrderFilter.optionTestOrders');

        expect(wrapper.emitted('filter-update')).toEqual([
            [
                'test-order-filter',
                [{ type: 'equals', field: 'isTest', value: true }],
                'true',
            ],
        ]);
    });

    /** @characterization */
    it('should reset the filter when all orders are selected', async () => {
        const wrapper = await createWrapper('true');

        await selectMtSelectOptionByText(wrapper, 'sw-order.filters.testOrderFilter.optionAllOrders');

        expect(wrapper.emitted('filter-reset')).toEqual([['test-order-filter']]);
        expect(wrapper.emitted('filter-update')).toBeUndefined();
    });

    /** @characterization */
    it('should select all orders while the filter is not set', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.findComponent({ name: 'MtSelect' }).props('modelValue')).toBe('all');
        expect(wrapper.find('.sw-base-filter__reset').exists()).toBe(false);
    });

    /** @characterization */
    it('should select the stored value and offer to reset it', async () => {
        const wrapper = await createWrapper('false');

        expect(wrapper.findComponent({ name: 'MtSelect' }).props('modelValue')).toBe('false');

        await wrapper.find('.sw-base-filter__reset').trigger('click');

        expect(wrapper.emitted('filter-reset')).toEqual([['test-order-filter']]);
    });
});
