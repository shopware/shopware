import template from './sw-order-test-order-filter.html.twig';

const { Criteria } = Shopware.Data;

const ALL_ORDERS = 'all';

type TestOrderFilter = {
    name: string;
    property: string;
    label: string;
    value: 'true' | 'false' | null;
};

/**
 * @sw-package checkout
 *
 * The "Order type" filter of the order list: all orders, real orders only or test orders only.
 * The boolean filter of the filter panel cannot name its options, so the order list brings its own.
 */
/**
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    emits: ['filter-update', 'filter-reset'],

    props: {
        filter: {
            type: Object as PropType<TestOrderFilter>,
            required: true,
        },

        active: {
            type: Boolean,
            required: true,
        },
    },

    computed: {
        selectedValue(): string {
            return this.filter.value ?? ALL_ORDERS;
        },

        options(): { value: string; label: string }[] {
            return [
                {
                    value: ALL_ORDERS,
                    label: this.$t('sw-order.filters.testOrderFilter.optionAllOrders'),
                },
                {
                    value: 'false',
                    label: this.$t('sw-order.filters.testOrderFilter.optionRealOrders'),
                },
                {
                    value: 'true',
                    label: this.$t('sw-order.filters.testOrderFilter.optionTestOrders'),
                },
            ];
        },
    },

    methods: {
        changeValue(newValue: string | null): void {
            if (newValue !== 'true' && newValue !== 'false') {
                this.resetFilter();

                return;
            }

            this.$emit(
                'filter-update',
                this.filter.name,
                [Criteria.equals(this.filter.property, newValue === 'true')],
                newValue,
            );
        },

        resetFilter(): void {
            this.$emit('filter-reset', this.filter.name);
        },
    },
});
