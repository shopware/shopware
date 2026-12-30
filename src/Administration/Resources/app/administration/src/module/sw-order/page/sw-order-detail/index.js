import template from './sw-order-detail.html.twig';
import './sw-order-detail.scss';
import '../../store/order-detail.store';
import { getCartErrorMessage } from '../../cart-error.helper';
import { getDeliveryDiscounts } from '../../order-delivery.helper';

/**
 * @sw-package checkout
 */

const { Store, Mixin } = Shopware;
const { Criteria } = Shopware.Data;
const ApiService = Shopware.Classes.ApiService;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: ['repositoryFactory', 'acl', 'orderService', 'feature'],

    provide() {
        return {
            /** @deprecated tag:v6.8.0 - swOrderDetailOnCreatedByIdChange will be removed */
            swOrderDetailOnCreatedByIdChange: this.updateCreatedById,
            /** @deprecated tag:v6.8.0 - swOrderDetailOnLoadingChange will be removed */
            swOrderDetailOnLoadingChange: this.onUpdateLoading,
            /** @deprecated tag:v6.8.0 - swOrderDetailOnEditingChange will be removed */
            swOrderDetailOnEditingChange: this.onUpdateEditing,
            swOrderDetailOnSaveAndRecalculate: this.onSaveAndRecalculate,
            swOrderDetailOnRecalculateAndReload: this.onRecalculateAndReload,
            swOrderDetailOnReloadEntityData: this.reloadEntityData,
            swOrderDetailOnSaveAndReload: this.saveAndReload,
            swOrderDetailOnSaveEdits: this.onSaveEdits,
            swOrderDetailAskAndSaveEdits: this.askAndSaveEdits,
            swOrderDetailOnError: this.onError,
            swOrderDetailHandleCartErrors: this.handleCartErrors,
        };
    },

    mixins: [Mixin.getByName('notification')],

    props: {
        orderId: {
            type: String,
            required: false,
            default: null,
        },
    },

    data() {
        return {
            /** @deprecated tag:v6.8.0 - isEditing will be removed, use editing instead */
            isEditing: false,
            /** @deprecated tag:v6.8.0 - createdById will be removed */
            createdById: '',
            isDisplayingLeavePageWarning: false,
            nextRoute: null,
            hasNewVersionId: false,
            versionOrderId: null,
            versionRequestId: 0,
            hasOrderDeepEdit: false,
            missingProductLineItems: [],
            promotionsToDelete: [],
            deliveryDiscountsToDelete: [],
            askForSaveBeforehand: null,
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(this.orderIdentifier),
        };
    },

    computed: {
        order: () => Store.get('swOrderDetail').order,

        versionContext: () => Store.get('swOrderDetail').versionContext,

        orderAddressIds: () => Store.get('swOrderDetail').orderAddressIds,

        editing: () => Store.get('swOrderDetail').editing,

        loading: () => Store.get('swOrderDetail').loading,

        /** @deprecated tag:v6.8.0 - isLoading will be removed, use loading.order instead */
        isLoading: {
            get() {
                Shopware.Feature.triggerDeprecationOrThrow(
                    'V6_8_0_0',
                    'sw-order-detail.isLoading is deprecated. Use loading.order instead.',
                );

                return this.loading.order;
            },
            set(value) {
                Shopware.Feature.triggerDeprecationOrThrow(
                    'V6_8_0_0',
                    'sw-order-detail.isLoading is deprecated. Use loading.order instead.',
                );

                Store.get('swOrderDetail').setLoading(['order', value]);
            },
        },

        isSaveSuccessful: {
            get() {
                return Store.get('swOrderDetail').savedSuccessful;
            },
            set(value) {
                Store.get('swOrderDetail').savedSuccessful = value;
            },
        },

        orderIdentifier() {
            return this.order?.orderNumber ?? '';
        },

        orderChanges() {
            if (!this.order) {
                return false;
            }

            return this.orderRepository.hasChanges(this.order);
        },

        showTabs() {
            return this.$route.meta.$module.routes.detail.children.length > 1;
        },

        showWarningTabStyle() {
            return this.isOrderEditing && this.$route.name === 'sw.order.detail.documents';
        },

        orderDetailTabs() {
            const createRouteTab = (label, routeName) => {
                const route = {
                    name: routeName,
                    params: { id: this.$route.params.id },
                };

                return {
                    label: this.$t(label),
                    name: route.name,
                    onClick: () => {
                        void this.$router.push(route);
                    },
                };
            };

            const documentsTab = createRouteTab('sw-order.detail.tabDocuments', 'sw.order.detail.documents');

            if (this.isOrderEditing) {
                documentsTab.badge = 'warning';
            }

            return [
                createRouteTab('sw-order.detail.tabGeneral', 'sw.order.detail.general'),
                createRouteTab('sw-order.detail.tabDetails', 'sw.order.detail.details'),
                documentsTab,
            ];
        },

        isOrderEditing() {
            return this.orderChanges || this.hasOrderDeepEdit || this.orderAddressIds?.length > 0;
        },

        orderRepository() {
            return this.repositoryFactory.create('order');
        },

        automaticPromotions() {
            return this.order.lineItems.filter((item) => item.type === 'promotion' && item.referencedId === null);
        },

        deliveryDiscounts() {
            return getDeliveryDiscounts(this.order);
        },

        orderCriteria() {
            const criteria = new Criteria(1, 25);

            criteria
                .addAssociation('currency')
                .addAssociation('orderCustomer.customer')
                .addAssociation('orderCustomer.salutation')
                .addAssociation('language');

            criteria
                .getAssociation('lineItems')
                .addFilter(Criteria.equals('parentId', null))
                .addSorting(Criteria.sort('position', 'ASC'));

            criteria.getAssociation('lineItems.children').addSorting(Criteria.sort('position', 'ASC'));

            criteria.addAssociation('salesChannel.domains');

            criteria
                .addAssociation('addresses.country')
                .addAssociation('addresses.countryState')
                .addAssociation('documents.documentType')
                .addAssociation('tags')
                .addAssociation('primaryOrderTransaction')
                .addAssociation('primaryOrderTransaction.paymentMethod')
                .addAssociation('primaryOrderTransaction.stateMachineState')
                .addAssociation('primaryOrderDelivery')
                .addAssociation('primaryOrderDelivery.shippingMethod')
                .addAssociation('primaryOrderDelivery.stateMachineState')
                .addAssociation('primaryOrderDelivery.shippingOrderAddress.country');

            criteria.addAssociation('deliveries.shippingMethod').addAssociation('deliveries.shippingOrderAddress.country');

            if (!Shopware.Feature.isActive('v6.8.0.0')) {
                criteria.addAssociation('transactions.paymentMethod');
            }

            criteria.addAssociation('stateMachineState');

            criteria
                .getAssociation('deliveries')
                .addAssociation('stateMachineState')
                .addSorting(Criteria.sort('shippingCosts.unitPrice', 'DESC'))
                .addSorting(Criteria.sort('id', 'ASC'));

            criteria
                .getAssociation('transactions')
                .addAssociation('stateMachineState')
                .addSorting(Criteria.sort('createdAt'));

            criteria.addAssociation('billingAddress');

            return criteria;
        },

        convertedProductLineItems() {
            return (
                this.order?.lineItems?.filter((lineItem) => {
                    return (
                        lineItem.payload?.isConvertedProductLineItem &&
                        lineItem.type === 'custom' &&
                        !this.missingProductLineItems.includes(lineItem)
                    );
                }) || []
            );
        },
    },

    watch: {
        orderId() {
            this.beforeDestroyComponent();

            this.hasOrderDeepEdit = false;
            this.missingProductLineItems = [];
            this.promotionsToDelete = [];
            this.deliveryDiscountsToDelete = [];

            this.createdComponent();
        },

        isOrderEditing(value) {
            this.updateEditing(value);
        },
    },

    beforeUnmount() {
        window.removeEventListener('pagehide', this.onPageHide);

        // Deselecting happens here and not in `beforeRouteLeave`, because leaving while editing
        // is confirmed through the leave page warning, which resumes the navigation on its own.
        Shopware.Store.get('shopwareApps').selectedIds = [];

        this.beforeDestroyComponent();
    },

    beforeRouteLeave(to, from, next) {
        if (this.isOrderEditing) {
            this.nextRoute = next;
            this.isDisplayingLeavePageWarning = true;

            return;
        }

        next();
    },

    beforeRouteUpdate(to, from, next) {
        if (to.params.id !== from.params.id && this.isOrderEditing) {
            this.nextRoute = next;
            this.isDisplayingLeavePageWarning = true;

            return;
        }

        next();
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            Shopware.ExtensionAPI.publishData({
                id: 'sw-order-detail-base__order',
                path: 'order',
                scope: this,
            });

            window.addEventListener('pagehide', this.onPageHide);

            Shopware.Store.get('shopwareApps').selectedIds = this.orderId ? [this.orderId] : [];

            Shopware.Store.get('swOrderDetail').setLoading(['order', true]);
            this.createNewVersionId().finally(() => {
                Shopware.Store.get('swOrderDetail').setLoading(['order', false]);
            });
        },

        onPageHide(event) {
            if (event.persisted) {
                return;
            }

            this.beforeDestroyComponent(true);
        },

        beforeDestroyComponent(useKeepalive = false) {
            Store.get('swOrderDetail').setOrderAddressIds(null);
            Store.get('swOrderDetail').resetCustomer();
            this.versionRequestId += 1;

            if (this.hasNewVersionId) {
                const oldVersionContext = this.versionContext;
                Store.get('swOrderDetail').versionContext = Shopware.Context.api;
                this.hasNewVersionId = false;

                // clean up recently created version
                if (useKeepalive) {
                    this.orderRepository.deleteVersionWithKeepalive(this.versionOrderId, oldVersionContext.versionId);

                    return;
                }

                this.orderRepository.deleteVersion(this.versionOrderId, oldVersionContext.versionId);
            }
        },

        /**
         * @deprecated tag:v6.8.0 - createdById will be removed (there is a template usage that needs to be removed as well)
         */
        updateCreatedById(createdById) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-detail.updateCreatedById() is deprecated and createdById will be removed (there is a template usage that needs to be removed as well).',
            );

            this.createdById = createdById;
        },

        /**
         * @deprecated tag:v6.8.0 - will be removed without replacement
         */
        onChangeLanguage() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-detail.onChangeLanguage() is deprecated. Will be removed without replacement.',
            );
        },

        /**
         * @private
         * @deprecated tag:v6.8.0 - Will be removed with `onChangeLanguage`
         *
         * Calls `onChangeLanguage` for the template with its deprecation silenced,
         * so an override of it keeps working.
         */
        deprecatedOnChangeLanguage(languageId) {
            Shopware.Feature.silence('V6_8_0_0', () => {
                this.onChangeLanguage(languageId);
            });
        },

        saveEditsFinish() {
            this.isSaveSuccessful = false;

            // @deprecated tag:v6.8.0 - Will be removed, the editing state moved to the `swOrderDetail` store
            if (!Shopware.Feature.isActive('V6_8_0_0')) {
                this.isEditing = false;
            }
        },

        /**
         * @deprecated tag:v6.8.0 - will be removed without replacement
         */
        onStartEditing() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-detail.onStartEditing() is deprecated. Will be removed without replacement.',
            );
        },

        async onSaveEdits() {
            Store.get('swOrderDetail').setLoading(['order', true]);

            await this.handleOrderAddressUpdate(this.orderAddressIds);

            if (this.promotionsToDelete.length > 0) {
                this.order.lineItems = this.order.lineItems.filter(
                    (lineItem) => !this.promotionsToDelete.includes(lineItem.id),
                );
            }

            if (this.order.lineItems.length === 0) {
                this.createNotificationError({
                    message: this.$t('sw-order.detail.messageEmptyLineItems'),
                });

                this.createNewVersionId().then(() => {
                    Store.get('swOrderDetail').setLoading(['order', false]);
                });

                return;
            }

            if (this.deliveryDiscountsToDelete.length > 0) {
                this.order.deliveries = this.order.deliveries.filter(
                    (delivery) => !this.deliveryDiscountsToDelete.includes(delivery.id),
                );
            }

            await this.orderRepository
                .save(this.order, this.versionContext)
                .then(() => {
                    this.hasOrderDeepEdit = false;
                    this.promotionsToDelete = [];
                    this.deliveryDiscountsToDelete = [];

                    const editedContext = this.versionContext;
                    const requestId = this.versionRequestId;

                    // Release the version before merging, so unloading the page cannot discard a version being merged.
                    Store.get('swOrderDetail').versionContext = Shopware.Context.api;
                    this.hasNewVersionId = false;

                    return this.orderRepository.mergeVersion(this.order.versionId).then(
                        () =>
                            this.createNewVersionId().then(() => {
                                this.isSaveSuccessful = true;
                            }),
                        async (error) => {
                            this.onError(error);

                            // Take the version back unless `onError` did, or the next edit would change the live order.
                            if (requestId === this.versionRequestId && !this.hasNewVersionId) {
                                Store.get('swOrderDetail').versionContext = editedContext;
                                this.hasNewVersionId = true;
                                this.hasOrderDeepEdit = true;

                                await this.reloadEntityData(false);

                                // An error after the merge leaves no version, so this loaded the live order.
                                if (this.order.versionId !== editedContext.versionId) {
                                    this.hasOrderDeepEdit = false;

                                    await this.createNewVersionId();
                                }
                            }
                        },
                    );
                })
                .catch((error) => {
                    this.onError(error);
                })
                .finally(() => {
                    Store.get('swOrderDetail').setLoading(['order', false]);
                });
        },

        async handleOrderAddressUpdate(addressMappings) {
            const mappings = [];

            addressMappings.forEach((addressMapping) => {
                // If they are the same means that the address has not changed, so skip it
                if (addressMapping.customerAddressId === addressMapping.orderAddressId) {
                    return;
                }

                const mapping = {
                    customerAddressId: addressMapping.customerAddressId,
                    type: addressMapping.type,
                };

                if (addressMapping.type === 'shipping') {
                    mapping.deliveryId = addressMapping.deliveryId ?? this.order.primaryOrderDeliveryId;

                    if (!Shopware.Feature.isActive('v6.8.0.0')) {
                        mapping.deliveryId = this.order.deliveries[0].id;
                    }
                }

                mappings.push(mapping);
            });

            if (mappings.length === 0) {
                return;
            }

            await this.updateOrderAddresses(mappings).catch((error) => {
                this.createNotificationError({
                    message: error,
                });
            });
        },

        onCancelEditing() {
            Store.get('swOrderDetail').setLoading(['order', true]);
            Store.get('error').resetApiErrors();

            const oldVersionContext = this.versionContext;
            Store.get('swOrderDetail').versionContext = Shopware.Context.api;
            this.hasNewVersionId = false;

            return this.orderRepository
                .deleteVersion(this.orderId, oldVersionContext.versionId)
                .then(() => {
                    this.hasOrderDeepEdit = false;
                })
                .catch((error) => {
                    this.onError(error);
                })
                .finally(() => {
                    this.missingProductLineItems = [];

                    return this.createNewVersionId().then(() => {
                        Store.get('swOrderDetail').setLoading(['order', false]);
                    });
                });
        },

        async onSaveAndRecalculate() {
            await this.saveAndReload(() => {
                return this.orderService
                    .recalculateOrder(this.orderId, this.versionContext.versionId, {}, {})
                    .then(this.handleCartErrors.bind(this));
            });
        },

        async onRecalculateAndReload() {
            Store.get('swOrderDetail').setLoading(['recalculation', true]);

            try {
                await this.orderService
                    .recalculateOrder(this.orderId, this.versionContext.versionId, {}, {})
                    .then(this.handleCartErrors.bind(this));
                await this.reloadEntityData();
            } catch (error) {
                this.onError(error, true);
            } finally {
                Store.get('swOrderDetail').setLoading(['recalculation', false]);
            }
        },

        /**
         * @deprecated tag:v6.8.0 - Will be replaced by `saveAndReload`
         */
        onSaveAndReload() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-detail.onSaveAndReload() is deprecated. Will be replaced by `saveAndReload`.',
            );

            return this.saveAndReload();
        },

        async saveAndReload(afterSaveFn = null) {
            Store.get('swOrderDetail').setLoading(['recalculation', true]);

            let isRecalculation = false;

            try {
                await this.orderRepository.save(this.order, this.versionContext);
                if (afterSaveFn) {
                    isRecalculation = true;
                    await afterSaveFn();
                }
                await this.reloadEntityData();
            } catch (error) {
                this.onError(error, isRecalculation);
            } finally {
                Store.get('swOrderDetail').setLoading(['recalculation', false]);
            }
        },

        /**
         * @deprecated tag:v6.8.0 - isLoading will be removed, use loading.order instead
         */
        onUpdateLoading(loadingValue) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-detail.onUpdateLoading() is deprecated. Use loading.order instead.',
            );

            Shopware.Feature.silence('V6_8_0_0', () => {
                this.isLoading = loadingValue;
            });
        },

        /**
         * @deprecated tag:v6.8.0 - isEditing will be removed, use editing instead
         */
        onUpdateEditing(editingValue) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-detail.onUpdateEditing() is deprecated. Use editing instead.',
            );

            this.isEditing = editingValue;
        },

        onError(error, isRecalculation = false) {
            const apiError = error?.response?.data?.errors?.[0];
            const translationKey = `global.error-codes.${apiError?.code}`;
            const details = this.$te(translationKey) ? this.$t(translationKey) : (apiError?.detail ?? '');

            if (isRecalculation) {
                this.createNotificationError({
                    message: this.$t('sw-order.detail.messageRecalculationError') + details,
                });

                return;
            }

            const message = this.$t('sw-order.detail.messageSaveError');

            this.createNotificationError({
                message: details ? `${message}: ${details}` : message,
            });
        },

        onLeaveModalClose() {
            this.nextRoute(false);
            this.nextRoute = null;
            this.isDisplayingLeavePageWarning = false;
        },

        onLeaveModalConfirm() {
            this.isDisplayingLeavePageWarning = false;

            Store.get('swOrderDetail').editing = false;

            this.$nextTick(() => {
                this.nextRoute();
            });
        },

        reloadEntityData(isSaved = true) {
            return this.orderRepository.get(this.orderId, this.versionContext, this.orderCriteria).then((response) => {
                if (this.$route.name !== 'sw.order.detail.documents' && isSaved) {
                    this.hasOrderDeepEdit = true;
                }

                Store.get('swOrderDetail').order = response;
            });
        },

        createNewVersionId() {
            // Reset the current version context
            Store.get('swOrderDetail').versionContext = Shopware.Context.api;
            Store.get('swOrderDetail').setOrderAddressIds(null);
            this.hasNewVersionId = false;

            const orderId = this.orderId;
            this.versionRequestId += 1;
            const requestId = this.versionRequestId;

            if (!this.acl.can('order.editor')) {
                return this.reloadEntityData(false);
            }

            return this.orderRepository.createVersion(orderId).then((newContext) => {
                if (requestId !== this.versionRequestId) {
                    this.orderRepository.deleteVersion(orderId, newContext.versionId);

                    return null;
                }

                this.hasNewVersionId = true;
                this.versionOrderId = orderId;

                Store.get('swOrderDetail').versionContext = newContext;

                return this.reloadEntityData(false).then(() => this.convertMissingProductLineItems());
            });
        },

        updateOrderAddresses(mappings) {
            return this.orderService.updateOrderAddresses(
                this.orderId,
                mappings,
                {},
                ApiService.getVersionHeader(this.order.versionId),
            );
        },

        updateEditing(value) {
            Store.get('swOrderDetail').editing = value;
        },

        convertMissingProductLineItems() {
            this.missingProductLineItems =
                this.order?.lineItems?.filter((lineItem) => {
                    return lineItem.productId === null && lineItem.type === 'product';
                }) || [];

            if (this.missingProductLineItems.length === 0) {
                return Promise.resolve();
            }

            this.missingProductLineItems.forEach((lineItem) => {
                lineItem.type = 'custom';
                lineItem.productId = null;
                lineItem.referencedId = null;
                lineItem.payload.isConvertedProductLineItem = true;
            });

            return this.orderRepository.save(this.order, this.versionContext);
        },

        handleCartErrors(response) {
            if (!response?.data?.errors) {
                return;
            }

            Object.values(response.data.errors).forEach((error) => {
                const message = getCartErrorMessage(error);

                switch (error.level) {
                    case 0: {
                        this.createNotificationInfo({ message });
                        break;
                    }

                    case 10: {
                        this.createNotificationWarning({ message });
                        break;
                    }

                    default: {
                        this.createNotificationError({ message });
                        break;
                    }
                }
            });
        },

        /**
         * Asks the user to save pending edits before e.g. doing a status change.
         * This will trigger `onSaveEdits` and therefore merge the versioned order.
         *
         * @returns Promise<bool> - `true` if it's safe to proceed (e.g. edits were saved)
         *  or `false` if the user wants to cancel the action.
         */
        askAndSaveEdits(reason = 'status') {
            if (!this.isOrderEditing) {
                return Promise.resolve(true);
            }

            return new Promise((resolve, reject) => {
                this.askForSaveBeforehand = {
                    reason: this.$t(`sw-order.saveChangesBeforehandModal.${reason}Description`),
                    resolve,
                    reject,
                };
            });
        },

        async onAskAndSaveEditsConfirm() {
            await this.onSaveEdits();
            this.askForSaveBeforehand.resolve(this.isSaveSuccessful);
            this.askForSaveBeforehand = null;
        },

        onAskAndSaveEditsCancel() {
            this.askForSaveBeforehand.resolve(false);
            this.askForSaveBeforehand = null;
        },
    },
};
