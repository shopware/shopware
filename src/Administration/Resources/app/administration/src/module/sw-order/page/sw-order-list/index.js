import template from './sw-order-list.html.twig';
import './sw-order-list.scss';
import { deprecatedComputed, deprecatedMethods } from './deprecated-members';

/**
 * @sw-package checkout
 */

const { Mixin, Context } = Shopware;
const { Criteria } = Shopware.Data;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: [
        'repositoryFactory',
        'stateStyleDataProviderService',
        'acl',
        'filterFactory',
        'feature',
    ],

    mixins: [Mixin.getByName('listing')],

    data() {
        return {
            orders: [],
            sortBy: 'orderDateTime',
            sortDirection: 'DESC',
            isLoading: false,
            /**
             * @deprecated tag:v6.8.0 - will be removed without replacement
             */
            filterLoading: false,
            showDeleteModal: false,
            filterCriteria: [],
            defaultFilters: [
                'order-number-filter',
                'customer-number-filter',
                'affiliate-code-filter',
                'campaign-code-filter',
                'promotion-code-filter',
                'document-filter',
                'order-date-filter',
                'order-value-filter',
                'status-filter',
                'payment-status-filter',
                'delivery-status-filter',
                'payment-method-filter',
                'shipping-method-filter',
                'sales-channel-filter',
                'billing-country-filter',
                'customer-group-filter',
                'shipping-country-filter',
                'tag-filter',
                'line-item-filter',
            ],
            storeKey: 'grid.filter.order',
            activeFilterNumber: 0,
            showBulkEditModal: false,
            searchConfigEntity: 'order',
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(),
        };
    },

    computed: {
        ...deprecatedComputed,

        hasActiveSearchOrFilter() {
            return this.activeFilterNumber > 0 || this.isValidTerm(this.term);
        },

        orderRepository() {
            return this.repositoryFactory.create('order');
        },

        orderColumns() {
            return this.getOrderColumns();
        },

        orderCriteria() {
            const criteria = new Criteria(this.page, this.limit);

            criteria.setTerm(this.term);

            this.sortBy.split(',').forEach((sortBy) => {
                criteria.addSorting(Criteria.sort(sortBy, this.sortDirection));
            });

            this.filterCriteria.forEach((filter) => {
                criteria.addFilter(filter);
            });

            criteria.addAssociation('billingAddress');
            criteria.addAssociation('salesChannel');
            criteria.addAssociation('orderCustomer');
            criteria.addAssociation('currency');
            criteria.addAssociation('documents');
            criteria.addAssociation('stateMachineState');
            criteria.addAssociation('primaryOrderTransaction.stateMachineState');
            criteria.addAssociation('primaryOrderDelivery.stateMachineState');
            criteria.addAssociation('primaryOrderDelivery.shippingOrderAddress');

            if (!Shopware.Feature.isActive('v6.8.0.0')) {
                criteria.addAssociation('addresses');

                criteria
                    .getAssociation('transactions')
                    .addAssociation('stateMachineState')
                    .addSorting(Criteria.sort('createdAt'));

                criteria
                    .addAssociation('primaryOrderTransaction.paymentMethod')
                    .addAssociation('primaryOrderDelivery.shippingMethod')
                    .addAssociation('primaryOrderDelivery.shippingOrderAddress.country');

                criteria
                    .getAssociation('deliveries')
                    .addAssociation('stateMachineState')
                    .addAssociation('shippingOrderAddress')
                    .addAssociation('shippingMethod')
                    .addSorting(Criteria.sort('shippingCosts.unitPrice', 'DESC'))
                    .addSorting(Criteria.sort('id', 'ASC'));
            }

            return criteria;
        },

        salesChannelCriteria() {
            const criteria = new Criteria(1, 25);
            criteria.addSorting(Criteria.sort('name'));

            return criteria;
        },

        listFilterOptions() {
            return {
                'order-number-filter': {
                    property: 'orderNumber',
                    type: 'string-filter',
                    label: this.$t('sw-order.filters.orderNumberFilter.label'),
                    placeholder: this.$t('sw-order.filters.orderNumberFilter.placeholder'),
                    valueProperty: 'key',
                    labelProperty: 'key',
                    criteriaFilterType: 'equalsAny',
                },
                'sales-channel-filter': {
                    property: 'salesChannel',
                    label: this.$t('sw-order.filters.salesChannelFilter.label'),
                    placeholder: this.$t('sw-order.filters.salesChannelFilter.placeholder'),
                    criteria: this.salesChannelCriteria,
                },
                'order-value-filter': {
                    property: 'amountTotal',
                    type: 'number-filter',
                    label: this.$t('sw-order.filters.orderValueFilter.label'),
                    fromFieldLabel: null,
                    toFieldLabel: null,
                    fromPlaceholder: this.$t('global.default.from'),
                    toPlaceholder: this.$t('global.default.to'),
                },
                'payment-status-filter': {
                    property: 'primaryOrderTransaction.stateMachineState',
                    criteria: this.getStatusCriteria('order_transaction.state'),
                    label: this.$t('sw-order.filters.paymentStatusFilter.label'),
                    placeholder: this.$t('sw-order.filters.paymentStatusFilter.placeholder'),
                },
                'delivery-status-filter': {
                    property: 'primaryOrderDelivery.stateMachineState',
                    criteria: this.getStatusCriteria('order_delivery.state'),
                    label: this.$t('sw-order.filters.deliveryStatusFilter.label'),
                    placeholder: this.$t('sw-order.filters.deliveryStatusFilter.placeholder'),
                },
                'status-filter': {
                    property: 'stateMachineState',
                    criteria: this.getStatusCriteria('order.state'),
                    label: this.$t('sw-order.filters.statusFilter.label'),
                    placeholder: this.$t('sw-order.filters.statusFilter.placeholder'),
                },
                'order-date-filter': {
                    property: 'orderDateTime',
                    label: this.$t('sw-order.filters.orderDateFilter.label'),
                    dateType: 'date',
                    fromFieldLabel: null,
                    toFieldLabel: null,
                    showTimeframe: true,
                },
                'customer-number-filter': {
                    property: 'orderCustomer.customer.customerNumber',
                    type: 'string-filter',
                    label: this.$t('sw-order.filters.customerNumberFilter.label'),
                    placeholder: this.$t('sw-order.filters.customerNumberFilter.placeholder'),
                    valueProperty: 'key',
                    labelProperty: 'key',
                    criteriaFilterType: 'equals',
                },
                'tag-filter': {
                    property: 'tags',
                    label: this.$t('sw-order.filters.tagFilter.label'),
                    placeholder: this.$t('sw-order.filters.tagFilter.placeholder'),
                },
                'affiliate-code-filter': {
                    property: 'affiliateCode',
                    type: 'string-filter',
                    label: this.$t('sw-order.filters.affiliateCodeFilter.label'),
                    placeholder: this.$t('sw-order.filters.affiliateCodeFilter.placeholder'),
                    valueProperty: 'key',
                    labelProperty: 'key',
                },
                'campaign-code-filter': {
                    property: 'campaignCode',
                    type: 'string-filter',
                    label: this.$t('sw-order.filters.campaignCodeFilter.label'),
                    placeholder: this.$t('sw-order.filters.campaignCodeFilter.placeholder'),
                    valueProperty: 'key',
                    labelProperty: 'key',
                },
                'promotion-code-filter': {
                    property: 'lineItems.payload.code',
                    type: 'string-filter',
                    label: this.$t('sw-order.filters.promotionCodeFilter.label'),
                    placeholder: this.$t('sw-order.filters.promotionCodeFilter.placeholder'),
                    valueProperty: 'key',
                    labelProperty: 'key',
                    additionalFilters: [Criteria.equals('lineItems.type', 'promotion')],
                },
                'document-filter': {
                    property: 'documents',
                    label: this.$t('sw-order.filters.documentFilter.label'),
                    placeholder: this.$t('sw-order.filters.documentFilter.placeholder'),
                    optionHasCriteria: this.$t('sw-order.filters.documentFilter.textHasCriteria'),
                    optionNoCriteria: this.$t('sw-order.filters.documentFilter.textNoCriteria'),
                },
                'payment-method-filter': {
                    property: 'primaryOrderTransaction.paymentMethod',
                    label: this.$t('sw-order.filters.paymentMethodFilter.label'),
                    placeholder: this.$t('sw-order.filters.paymentMethodFilter.placeholder'),
                },
                'shipping-method-filter': {
                    property: 'primaryOrderDelivery.shippingMethod',
                    label: this.$t('sw-order.filters.shippingMethodFilter.label'),
                    placeholder: this.$t('sw-order.filters.shippingMethodFilter.placeholder'),
                },
                'billing-country-filter': {
                    property: 'billingAddress.country',
                    label: this.$t('sw-order.filters.billingCountryFilter.label'),
                    placeholder: this.$t('sw-order.filters.billingCountryFilter.placeholder'),
                },
                'shipping-country-filter': {
                    property: 'primaryOrderDelivery.shippingOrderAddress.country',
                    label: this.$t('sw-order.filters.shippingCountryFilter.label'),
                    placeholder: this.$t('sw-order.filters.shippingCountryFilter.placeholder'),
                },
                'customer-group-filter': {
                    property: 'orderCustomer.customer.group',
                    label: this.$t('sw-order.filters.customerGroupFilter.label'),
                    placeholder: this.$t('sw-order.filters.customerGroupFilter.placeholder'),
                },
                'line-item-filter': {
                    property: 'lineItems.product',
                    label: this.$t('sw-order.filters.productFilter.label'),
                    placeholder: this.$t('sw-order.filters.productFilter.placeholder'),
                    criteria: this.productCriteria,
                    displayVariants: true,
                },
            };
        },

        listFilters() {
            return this.filterFactory.create('order', this.listFilterOptions);
        },

        productCriteria() {
            const productCriteria = new Criteria(1, 25);
            productCriteria.addAssociation('options.group');

            return productCriteria;
        },

        currencyFilter() {
            return Shopware.Filter.getByName('currency');
        },

        assetFilter() {
            return Shopware.Filter.getByName('asset');
        },

        adminEsEnable() {
            if (!Shopware.Feature.isActive('ENABLE_OPENSEARCH_FOR_ADMIN_API')) {
                return false;
            }

            return Context.app.adminEsEnable ?? false;
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        ...deprecatedMethods,

        createdComponent() {},

        onEdit(order) {
            if (order?.id) {
                this.$router.push({
                    name: 'sw.order.detail',
                    params: {
                        id: order.id,
                    },
                });
            }
        },

        onInlineEditSave(order) {
            order.save();
        },

        onChangeLanguage() {
            this.getList();
        },

        async getList() {
            this.isLoading = true;

            let criteria = await Shopware.Service('filterService').mergeWithStoredFilters(this.storeKey, this.orderCriteria);

            if (this.adminEsEnable) {
                criteria.setTerm(this.term);
            } else {
                criteria = await this.addQueryScores(this.term, criteria);
            }

            this.activeFilterNumber = criteria.filters.length;

            if (!this.entitySearchable) {
                this.isLoading = false;
                this.total = 0;

                return;
            }

            if (this.freshSearchTerm) {
                criteria.resetSorting();
            }

            try {
                const response = await this.orderRepository.search(criteria);

                this.total = response.total;
                this.orders = response;
                this.isLoading = false;
            } catch {
                this.isLoading = false;
            }
        },

        disableDeletion(order) {
            if (!this.acl.can('order.deleter')) {
                return true;
            }

            return order.documents.length > 0;
        },

        getOrderColumns() {
            return [
                {
                    property: 'orderNumber',
                    label: 'sw-order.list.columnOrderNumber',
                    routerLink: 'sw.order.detail',
                    allowResize: true,
                    primary: true,
                },
                {
                    property: 'salesChannel.name',
                    label: 'sw-order.list.columnSalesChannel',
                    allowResize: true,
                    visible: false,
                },
                {
                    property: 'orderCustomer.firstName',
                    dataIndex: 'orderCustomer.lastName,orderCustomer.firstName',
                    label: 'sw-order.list.columnCustomerName',
                    allowResize: true,
                },
                {
                    property: 'orderCustomer.company',
                    label: 'sw-order.list.columnCustomerCompany',
                    allowResize: true,
                    visible: false,
                },
                {
                    property: 'billingAddressId',
                    dataIndex: 'billingAddress.street',
                    label: 'sw-order.list.columnBillingAddress',
                    allowResize: true,
                    visible: false,
                },
                {
                    property: 'primaryOrderDelivery.shippingOrderAddress.street',
                    label: 'sw-order.list.columnDeliveryAddress',
                    allowResize: true,
                },
                {
                    property: 'amountTotal',
                    label: 'sw-order.list.columnAmount',
                    align: 'right',
                    allowResize: true,
                },
                {
                    property: 'stateMachineState.name',
                    label: 'sw-order.list.columnState',
                    allowResize: true,
                },
                {
                    property: 'primaryOrderTransaction.stateMachineState.name',
                    label: 'sw-order.list.columnTransactionState',
                    allowResize: true,
                },
                {
                    property: 'primaryOrderDelivery.stateMachineState.name',
                    label: 'sw-order.list.columnDeliveryState',
                    allowResize: true,
                },
                {
                    property: 'orderDateTime',
                    label: 'sw-order.list.orderDate',
                    allowResize: true,
                },
                {
                    property: 'affiliateCode',
                    inlineEdit: 'string',
                    label: 'sw-order.list.columnAffiliateCode',
                    allowResize: true,
                    visible: false,
                },
                {
                    property: 'campaignCode',
                    inlineEdit: 'string',
                    label: 'sw-order.list.columnCampaignCode',
                    allowResize: true,
                    visible: false,
                },
            ];
        },

        getVariantFromOrderState(order) {
            const style = this.stateStyleDataProviderService.getStyle('order.state', order.stateMachineState.technicalName);

            return style.colorCode;
        },

        getVariantFromPaymentState(order) {
            const technicalName = this.orderTransactionState(order)?.technicalName;

            return this.stateStyleDataProviderService.getStyle('order_transaction.state', technicalName).colorCode;
        },

        getVariantFromDeliveryState(order) {
            const technicalName = this.orderDeliveryState(order)?.technicalName;

            return this.stateStyleDataProviderService.getStyle('order_delivery.state', technicalName).colorCode;
        },

        /**
         * @private
         *
         * The shipping address the delivery address column shows for `order`.
         */
        orderDeliveryAddress(order) {
            // @deprecated tag:v6.8.0 - `getDeliveryAddress` will be removed, use order.primaryOrderDelivery.shippingOrderAddress instead, only the body of this `if` stays
            if (Shopware.Feature.isActive('V6_8_0_0')) {
                return order.primaryOrderDelivery?.shippingOrderAddress ?? null;
            }

            return Shopware.Feature.silence('V6_8_0_0', () => this.getDeliveryAddress(order));
        },

        /**
         * @private
         *
         * The delivery state the delivery state column shows for `order`.
         */
        orderDeliveryState(order) {
            // @deprecated tag:v6.8.0 - `getDeliveryState` will be removed, use order.primaryOrderDelivery.stateMachineState instead, only the body of this `if` stays
            if (Shopware.Feature.isActive('V6_8_0_0')) {
                return order.primaryOrderDelivery?.stateMachineState ?? null;
            }

            return Shopware.Feature.silence('V6_8_0_0', () => this.getDeliveryState(order));
        },

        /**
         * @private
         *
         * The payment state the transaction state column shows for `order`.
         */
        orderTransactionState(order) {
            // @deprecated tag:v6.8.0 - `getTransactionState` will be removed, use order.primaryOrderTransaction.stateMachineState instead, only the body of this `if` stays
            if (Shopware.Feature.isActive('V6_8_0_0')) {
                return order.primaryOrderTransaction?.stateMachineState ?? null;
            }

            return Shopware.Feature.silence('V6_8_0_0', () => this.getTransactionState(order));
        },

        /**
         * @private
         *
         * Applies the criteria of the filter sidebar to the listing.
         */
        onFilterCriteriaChanged(criteria) {
            // @deprecated tag:v6.8.0 - `updateCriteria` of this component will be removed, use the listing mixin implementation directly, only the body of this `if` stays
            if (Shopware.Feature.isActive('V6_8_0_0')) {
                Mixin.getByName('listing').methods.updateCriteria.call(this, criteria);
                return;
            }

            Shopware.Feature.silence('V6_8_0_0', () => {
                this.updateCriteria(criteria);
            });
        },

        onDelete(id) {
            this.showDeleteModal = id;
        },

        onCloseDeleteModal() {
            this.showDeleteModal = false;
        },

        onConfirmDelete(id) {
            this.showDeleteModal = false;

            return this.orderRepository.delete(id).then(() => {
                this.$refs.orderGrid.resetSelection();
                this.getList();
            });
        },

        getStatusCriteria(value) {
            const criteria = new Criteria(1, 25);

            criteria.addFilter(Criteria.equals('stateMachine.technicalName', value));

            return criteria;
        },

        async onBulkEditItems() {
            await this.$nextTick();

            const ordersExcludeDelivery = Object.values(this.$refs.orderGrid.selection).filter((order) => {
                if (!Shopware.Feature.isActive('v6.8.0.0')) {
                    return Shopware.Feature.silence('V6_8_0_0', () => !this.getDelivery(order));
                }
                return !order.primaryOrderDelivery;
            });
            const excludeDelivery = ordersExcludeDelivery.length > 0 ? '1' : '0';

            this.$router.push({
                name: 'sw.bulk.edit.order',
                params: {
                    excludeDelivery,
                },
            });
        },
    },
};
