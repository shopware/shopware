import template from './sw-order-detail-details.html.twig';
import './sw-order-detail-details.scss';
import { getShipments } from '../../order-delivery.helper';
import readDeprecatedComputed from 'src/core/helper/read-deprecated-computed.helper';

/**
 * @sw-package checkout
 */

const { Component, Store, Utils } = Shopware;
const { Criteria } = Shopware.Data;
const { mapPropertyErrors } = Component.getComponentHelper();

// Debounced apart from the deprecated `onShippingChargeEdited`, so its guard fires at the call instead of 800ms later.
const saveShippingCharge = Utils.debounce(function saveShippingCharge(amount) {
    if (amount >= 0) {
        this.delivery.shippingCosts.unitPrice = amount;
        this.delivery.shippingCosts.totalPrice = amount;
    }

    this.saveAndRecalculate();
}, 800);

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: {
        feature: {
            from: 'feature',
            default: null,
        },
        swOrderDetailOnSaveAndReload: {
            from: 'swOrderDetailOnSaveAndReload',
            default: null,
        },
        swOrderDetailOnSaveEdits: {
            from: 'swOrderDetailOnSaveEdits',
            default: null,
        },
        swOrderDetailOnLoadingChange: {
            from: 'swOrderDetailOnLoadingChange',
            default: null,
        },
        swOrderDetailOnSaveAndRecalculate: {
            from: 'swOrderDetailOnSaveAndRecalculate',
            default: null,
        },
        swOrderDetailOnReloadEntityData: {
            from: 'swOrderDetailOnReloadEntityData',
            default: null,
        },
        swOrderDetailOnError: {
            from: 'swOrderDetailOnError',
            default: null,
        },
        acl: {
            from: 'acl',
            default: null,
        },
        repositoryFactory: {
            from: 'repositoryFactory',
            default: null,
        },
        customFieldDataProviderService: {
            from: 'customFieldDataProviderService',
            default: null,
        },
    },

    emits: [
        'update-loading',
        'save-and-recalculate',
        'save-and-reload',
        'save-edits',
        'reload-entity-data',
        'error',
    ],

    props: {
        orderId: {
            type: String,
            required: true,
        },

        /** @deprecated tag:v6.8.0 - will be removed without replacement */
        isSaveSuccessful: {
            type: Boolean,
            required: false,
            default: false,
            deprecated: {
                version: 'v6.8.0.0',
                comment: 'Will be removed without replacement.',
            },
        },
    },

    data() {
        return {
            customFieldSets: [],
            showStateHistoryModal: false,
        };
    },

    computed: {
        /** @deprecated tag:v6.8.0 - will be removed, use loading.order instead */
        isLoading() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-detail-details.isLoading is deprecated. Use loading.order instead.',
            );

            return Store.get('swOrderDetail').isLoading;
        },

        order: () => Store.get('swOrderDetail').order,

        versionContext: () => Store.get('swOrderDetail').versionContext,

        orderAddressIds: () => Store.get('swOrderDetail').orderAddressIds,

        ...mapPropertyErrors('order', ['orderCustomer.email']),

        delivery() {
            if (!Shopware.Feature.isActive('v6.8.0.0')) {
                return this.order.deliveries.length > 0 && this.order.deliveries[0];
            }

            return this.order.primaryOrderDelivery;
        },

        shipments() {
            return getShipments(this.order);
        },

        transaction() {
            const primaryTransaction = this.order.primaryOrderTransactionId
                ? this.order.transactions.find((transaction) => transaction.id === this.order.primaryOrderTransactionId)
                : null;

            if (primaryTransaction) {
                return primaryTransaction;
            }

            for (let i = 0; i < this.order.transactions.length; i += 1) {
                if (!['cancelled', 'failed'].includes(this.order.transactions[i].stateMachineState.technicalName)) {
                    return this.order.transactions[i];
                }
            }

            if (!Shopware.Feature.isActive('v6.8.0.0')) {
                return this.order.transactions.last();
            }

            return this.order.primaryOrderTransaction;
        },

        // @deprecated tag:v6.8.0 - Use customFieldDataProviderService instead.
        customFieldSetRepository() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-detail-details.customFieldSetRepository is deprecated. Use customFieldDataProviderService instead.',
            );

            return this.repositoryFactory.create('custom_field_set');
        },

        // @deprecated tag:v6.8.0 - Use customFieldDataProviderService instead.
        customFieldSetCriteria() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-detail-details.customFieldSetCriteria is deprecated. Use customFieldDataProviderService instead.',
            );

            const criteria = new Criteria(1, null);
            criteria.addFilter(Criteria.equals('relations.entityName', 'order'));

            return criteria;
        },

        salesChannelCriteria() {
            const criteria = new Criteria(1, 25);

            if (this.order.salesChannelId) {
                criteria.addFilter(Criteria.equals('salesChannels.id', this.order.salesChannelId));
            }

            return criteria;
        },

        paymentMethodCriteria() {
            return new Criteria(1, 25);
        },

        taxStatus() {
            return this.order.price.taxStatus;
        },

        // @deprecated tag:v6.8.0 - Will be removed, will not be used anymore.
        currency() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-detail-details.currency is deprecated and will be removed, will not be used anymore.',
            );

            return this.order.currency;
        },

        billingAddress() {
            return this.order.addresses.find((address) => {
                return address.id === this.order.billingAddressId;
            });
        },

        shippingAddress() {
            return this.delivery.shippingOrderAddress;
        },

        selectedBillingAddressId() {
            const currentAddress = this.orderAddressIds.find((item) => item.type === 'billing');
            return currentAddress?.customerAddressId || this.billingAddress.id;
        },

        selectedShippingAddressId() {
            return this.getSelectedShippingAddressId(this.delivery);
        },

        // @deprecated tag:v6.8.0 - Will be removed, change shipping cost on order general view instead.
        shippingCosts: {
            get() {
                Shopware.Feature.triggerDeprecationOrThrow(
                    'V6_8_0_0',
                    'sw-order-detail-details.shippingCosts is deprecated. Change shipping cost on order general view instead.',
                );

                return this.delivery?.shippingCosts.totalPrice || 0.0;
            },
            set(value) {
                Shopware.Feature.triggerDeprecationOrThrow(
                    'V6_8_0_0',
                    'sw-order-detail-details.shippingCosts is deprecated. Change shipping cost on order general view instead.',
                );

                this.onShippingChargeEdited(value);
            },
        },

        /**
         * @private
         * @deprecated tag:v6.8.0 - Will be removed with `shippingCosts`
         *
         * Reads and writes `shippingCosts` for the template with its deprecation silenced,
         * so an override of it keeps working.
         */
        deprecatedShippingCosts: {
            get() {
                return readDeprecatedComputed('V6_8_0_0', this, 'shippingCosts');
            },
            set(value) {
                Shopware.Feature.silence('V6_8_0_0', () => {
                    this.shippingCosts = value;
                });
            },
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            this.loadingChange(true);

            this.customFieldDataProviderService.getCustomFieldSets('order', false, null).then((result) => {
                this.customFieldSets = result;
                this.loadingChange(false);
            });
        },

        // @deprecated tag:v6.8.0 - Will be removed, change shipping cost on order general view instead.
        onShippingChargeEdited(amount) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-detail-details.onShippingChargeEdited() is deprecated. Change shipping cost on order general view instead.',
            );

            saveShippingCharge.call(this, amount);
        },

        /**
         * @private
         * @deprecated tag:v6.8.0 - Will be removed with `onShippingChargeEdited`
         *
         * Calls `onShippingChargeEdited` for the template with its deprecation silenced,
         * so an override of it keeps working.
         */
        deprecatedOnShippingChargeEdited(amount) {
            Shopware.Feature.silence('V6_8_0_0', () => {
                this.onShippingChargeEdited(amount);
            });
        },

        loadingChange(loading) {
            // @deprecated tag:v6.8.0 - Will be removed, the order views keep their loading state in the `swOrderDetail` store
            if (!Shopware.Feature.isActive('V6_8_0_0')) {
                if (this.swOrderDetailOnLoadingChange) {
                    Shopware.Feature.silence('V6_8_0_0', () => {
                        this.swOrderDetailOnLoadingChange(loading);
                    });
                } else {
                    this.$emit('update-loading', loading);
                }

                return;
            }

            Store.get('swOrderDetail').setLoading(['order', loading]);
        },

        saveAndRecalculate() {
            if (this.swOrderDetailOnSaveAndRecalculate) {
                this.swOrderDetailOnSaveAndRecalculate();
            } else {
                this.$emit('save-and-recalculate');
            }
        },

        saveAndReload() {
            if (this.swOrderDetailOnSaveAndReload) {
                this.swOrderDetailOnSaveAndReload();
            } else {
                this.$emit('save-and-reload');
            }
        },

        onSaveEdits() {
            if (this.swOrderDetailOnSaveEdits) {
                this.swOrderDetailOnSaveEdits();
            } else {
                this.$emit('save-edits');
            }
        },

        reloadEntityData() {
            if (this.swOrderDetailOnReloadEntityData) {
                this.swOrderDetailOnReloadEntityData();
            } else {
                this.$emit('reload-entity-data');
            }
        },

        showError(error) {
            if (this.swOrderDetailOnError) {
                this.swOrderDetailOnError(error);
            } else {
                this.$emit('error', error);
            }
        },

        /**
         * @deprecated tag:v6.8.0 - will be removed without replacement
         */
        updateLoading(loadingValue) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-detail-details.updateLoading() is deprecated. Will be removed without replacement.',
            );

            Store.get('swOrderDetail').setLoading(['order', loadingValue]);
        },

        validateTrackingCode(searchTerm, delivery = this.delivery) {
            const trackingCode = searchTerm.trim();

            if (trackingCode.length <= 0) {
                return false;
            }

            const isExist = delivery?.trackingCodes?.find((code) => code === trackingCode);
            return !isExist;
        },

        shipmentCardTitle(index) {
            if (this.shipments.length === 1) {
                return this.$t('sw-order.detailsTab.labelDeliveryCard');
            }

            return this.$t('sw-order.detailDeliveries.cardTitleItems', { count: index + 1 });
        },

        getSelectedShippingAddressId(delivery) {
            const currentAddress = this.orderAddressIds.find(
                (item) => item.type === 'shipping' && (item.deliveryId ?? this.delivery?.id) === delivery.id,
            );

            return currentAddress?.customerAddressId || delivery.shippingOrderAddress.id;
        },

        onChangeOrderAddress(value) {
            Store.get('swOrderDetail').setOrderAddressIds(value);
        },

        onChangeShipmentAddress(delivery, value) {
            this.onChangeOrderAddress({ ...value, deliveryId: delivery.id });
        },
    },
};
