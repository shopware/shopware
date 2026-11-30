import './sw-order-promotion-field.scss';
import template from './sw-order-promotion-field.html.twig';
import { getCartErrorMessage } from '../../cart-error.helper';

/**
 * @sw-package checkout
 */
const { Store } = Shopware;
const { ChangesetGenerator } = Shopware.Data;

/**
 * Reads the deprecated computed `name` of `vm` for core, with the deprecations of 6.8 silenced, so an
 * override of it keeps working. Only the `deprecated…` wrapper computeds call it; core reads those.
 *
 * It runs the getter itself instead of reading the cached computed: Vue checks a cached computed that a
 * watcher or another computed depends on again later, outside of the silence, and would report it then.
 *
 * @private
 * @deprecated tag:v6.8.0 - Will be removed with the automatic promotion computeds
 */
function readDeprecatedComputed(vm, name) {
    const computed = vm.$options.computed[name];
    const getter = typeof computed === 'function' ? computed : computed.get;

    return Shopware.Feature.silence('V6_8_0_0', () => getter.call(vm, vm));
}

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: {
        swOrderDetailOnLoadingChange: {
            from: 'swOrderDetailOnLoadingChange',
            default: null,
        },
        swOrderDetailOnError: {
            from: 'swOrderDetailOnError',
            default: null,
        },
        swOrderDetailOnReloadEntityData: {
            from: 'swOrderDetailOnReloadEntityData',
            default: null,
        },
        swOrderDetailOnSaveAndReload: {
            from: 'swOrderDetailOnSaveAndReload',
            default: null,
        },
        swOrderDetailOnSaveAndRecalculate: {
            from: 'swOrderDetailOnSaveAndRecalculate',
            default: null,
        },
        swOrderDetailHandleCartErrors: {
            from: 'swOrderDetailHandleCartErrors',
            default: null,
        },
        repositoryFactory: {
            from: 'repositoryFactory',
            default: null,
        },
        orderService: {
            from: 'orderService',
            default: null,
        },
        acl: {
            from: 'acl',
            default: null,
        },
    },

    emits: [
        'error',
        'loading-change',
        'reload-entity-data',
        'save-and-reload',
        'save-and-recalculate',
    ],

    mixins: ['notification'],

    props: {
        isLoading: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    data() {
        return {
            promotionError: null,
            disabledAutoPromotions: false,
            promotionUpdates: [],
        };
    },

    computed: {
        order() {
            return Store.get('swOrderDetail').order;
        },

        isOrderLoading: () => Store.get('swOrderDetail').isLoading,

        versionContext() {
            return Store.get('swOrderDetail').versionContext;
        },

        orderLineItemRepository() {
            return this.repositoryFactory.create('order_line_item');
        },

        hasLineItem() {
            return this.order.lineItems.some((item) => item.hasOwnProperty('id'));
        },

        currency() {
            return this.order.currency;
        },

        manualPromotions() {
            const promotionIds = [];
            return this.order.lineItems.filter((item) => {
                if (item.type !== 'promotion' || item.referencedId === null) {
                    return false;
                }

                if (promotionIds.includes(item.referencedId)) {
                    return false;
                }

                promotionIds.push(item.referencedId);

                return true;
            });
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement
         */
        automaticPromotions() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-promotion-field.automaticPromotions is deprecated. Will be removed without replacement.',
            );

            return this.order.lineItems.filter((item) => item.type === 'promotion' && item.referencedId === null);
        },

        promotionCodeTags: {
            get() {
                return this.manualPromotions.map((item) => item.payload);
            },

            set(newValue) {
                const old = this.manualPromotions;

                this.promotionError = null;

                if (newValue.length < old.length) {
                    return;
                }

                const promotionCodeLength = old.length;
                const latestTag = newValue[promotionCodeLength];

                if (newValue.length > old.length) {
                    this.onSubmitCode(latestTag.code);
                }

                if (promotionCodeLength > 0 && latestTag.isInvalid) {
                    this.promotionError = {
                        detail: this.$t('sw-order.createBase.textInvalidPromotionCode'),
                    };
                }
            },
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement
         */
        hasAutomaticPromotions() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-promotion-field.hasAutomaticPromotions is deprecated. Will be removed without replacement.',
            );

            return this.deprecatedAutomaticPromotions.length > 0;
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement
         */
        changesetGenerator() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-promotion-field.changesetGenerator is deprecated. Will be removed without replacement.',
            );

            return new ChangesetGenerator();
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement
         *
         * @returns {boolean}
         */
        hasOrderUnsavedChanges() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-promotion-field.hasOrderUnsavedChanges is deprecated. Will be removed without replacement.',
            );

            return this.deprecatedChangesetGenerator.generate(this.order).changes !== null;
        },

        /**
         * @private
         * @deprecated tag:v6.8.0 - Will be removed with `automaticPromotions`
         *
         * Reads `automaticPromotions` for core with its deprecation silenced,
         * so an override of it keeps working.
         */
        deprecatedAutomaticPromotions() {
            return readDeprecatedComputed(this, 'automaticPromotions');
        },

        /**
         * @private
         * @deprecated tag:v6.8.0 - Will be removed with `hasAutomaticPromotions`
         *
         * Reads `hasAutomaticPromotions` for core with its deprecation silenced,
         * so an override of it keeps working.
         */
        deprecatedHasAutomaticPromotions() {
            return readDeprecatedComputed(this, 'hasAutomaticPromotions');
        },

        /**
         * @private
         * @deprecated tag:v6.8.0 - Will be removed with `changesetGenerator`
         *
         * Reads `changesetGenerator` for core with its deprecation silenced,
         * so an override of it keeps working.
         */
        deprecatedChangesetGenerator() {
            return readDeprecatedComputed(this, 'changesetGenerator');
        },

        /**
         * @private
         * @deprecated tag:v6.8.0 - Will be removed with `hasOrderUnsavedChanges`
         *
         * Reads `hasOrderUnsavedChanges` for core with its deprecation silenced,
         * so an override of it keeps working.
         */
        deprecatedHasOrderUnsavedChanges() {
            return readDeprecatedComputed(this, 'hasOrderUnsavedChanges');
        },

        promotionsRemoved() {
            return this.promotionUpdates.filter((e) => e.messageKey === 'promotion-discount-deleted');
        },

        promotionsAdded() {
            return this.promotionUpdates.filter((e) => e.messageKey === 'promotion-discount-added');
        },
    },

    watch: {
        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement
         *
         * Validate if switch can be toggled
         */
        disabledAutoPromotions(newState, oldState) {
            // @deprecated tag:v6.8.0 - Will be removed, automatic promotions without a code are no longer removable
            if (!Shopware.Feature.isActive('V6_8_0_0')) {
                // To prevent recursion when value is set in next tick
                if (oldState === this.deprecatedHasAutomaticPromotions) {
                    return;
                }

                Shopware.Feature.silence('V6_8_0_0', () => {
                    this.toggleAutomaticPromotions(newState);
                });
            }
        },
    },

    created() {
        // @deprecated tag:v6.8.0 - Will be removed together with this hook, automatic promotions without a code are no longer removable
        if (!Shopware.Feature.isActive('V6_8_0_0')) {
            // Watched inside the guard, so the major never reads the deprecated computed.
            this.$watch('deprecatedAutomaticPromotions', () => {
                // Sync value with database
                this.disabledAutoPromotions = !this.deprecatedHasAutomaticPromotions;
            });

            Shopware.Feature.silence('V6_8_0_0', () => {
                this.createdComponent();
            });
        }
    },

    methods: {
        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement
         */
        createdComponent() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-promotion-field.createdComponent() is deprecated. Will be removed without replacement.',
            );

            this.disabledAutoPromotions = !this.deprecatedHasAutomaticPromotions;
        },

        emitEntityData() {
            if (this.swOrderDetailOnReloadEntityData) {
                this.swOrderDetailOnReloadEntityData();
            } else {
                this.$emit('reload-entity-data');
            }
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement
         */
        emitLoadingChange(state) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-promotion-field.emitLoadingChange() is deprecated. Will be removed without replacement.',
            );

            Shopware.Store.get('swOrderDetail').setLoading(['recalculation', state]);
        },

        /**
         * To prevent losing unsaved changes on reloading the order,
         * we need to save the **versioned** order beforehand.
         */
        async saveAndReload(afterSaveFn = null) {
            if (this.swOrderDetailOnSaveAndReload) {
                await this.swOrderDetailOnSaveAndReload(afterSaveFn);
            } else {
                this.$emit('save-and-reload', afterSaveFn);
            }
        },

        async saveAndRecalculate() {
            if (this.swOrderDetailOnSaveAndRecalculate) {
                await this.swOrderDetailOnSaveAndRecalculate();
            } else {
                this.$emit('save-and-recalculate');
            }
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement
         */
        handleUnsavedOrderChangesResponse() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-promotion-field.handleUnsavedOrderChangesResponse() is deprecated. Will be removed without replacement.',
            );

            this.createNotificationWarning({
                message: this.$t('sw-order.detailBase.textUnsavedChanges', 0),
            });
        },

        handleError(error) {
            Shopware.Store.get('swOrderDetail').setLoading(['recalculation', false]);

            if (this.swOrderDetailOnError) {
                this.swOrderDetailOnError(error);
            } else {
                this.$emit('error', error);
            }
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement. See `applyAutomaticPromotions` for an alternative
         */
        deleteAutomaticPromotions() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-promotion-field.deleteAutomaticPromotions() is deprecated. Will be removed without replacement. See `applyAutomaticPromotions` for an alternative.',
            );

            if (this.deprecatedAutomaticPromotions.length === 0) {
                return Promise.resolve();
            }

            const deletionPromises = this.deprecatedAutomaticPromotions.map((promotion) => {
                return this.orderLineItemRepository.delete(promotion.id, this.versionContext);
            });

            return Promise.all(deletionPromises)
                .then(() => {
                    this.deprecatedAutomaticPromotions.forEach((promotion) => {
                        this.createNotificationSuccess({
                            message: this.$t('sw-order.detailBase.textPromotionRemoved', { promotion: promotion.label }, 0),
                        });
                    });
                })
                .catch(this.handleError.bind(this));
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement. See `applyAutomaticPromotions` for an alternative
         */
        async toggleAutomaticPromotions(state) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-promotion-field.toggleAutomaticPromotions() is deprecated. Will be removed without replacement. See `applyAutomaticPromotions` for an alternative.',
            );
            // Ends the caller's `Feature.silence()` before the body, so it silences only this guard.
            await Promise.resolve();

            if (this.deprecatedHasOrderUnsavedChanges) {
                Shopware.Feature.silence('V6_8_0_0', () => {
                    this.handleUnsavedOrderChangesResponse();
                });

                this.$nextTick(() => {
                    this.disabledAutoPromotions = !state;
                });

                return Promise.resolve();
            }

            Shopware.Store.get('swOrderDetail').setLoading(['recalculation', true]);

            await this.saveAndReload();

            // `silence()` throws on a returned promise, and only the synchronous guards need the silence.
            let deletion;
            let toggling;
            Shopware.Feature.silence('V6_8_0_0', () => {
                deletion = this.deleteAutomaticPromotions();
            });
            await deletion;

            Shopware.Feature.silence('V6_8_0_0', () => {
                toggling = this.orderService.toggleAutomaticPromotions(this.order.id, this.order.versionId, state);
            });

            return toggling.then(this.handlePromotionResponse.bind(this)).catch(this.handleError.bind(this));
        },

        async applyAutomaticPromotions() {
            await this.saveAndReload(() =>
                this.orderService
                    .applyAutomaticPromotions(this.order.id, this.order.versionId)
                    .then(this.handlePromotionResponse.bind(this))
                    .catch(this.handleError.bind(this)),
            );
        },

        async onSubmitCode(code) {
            // @deprecated tag:v6.8.0 - `emitLoadingChange` will be removed without replacement, only the body of this `if` stays
            if (Shopware.Feature.isActive('V6_8_0_0')) {
                Store.get('swOrderDetail').setLoading(['recalculation', true]);
            } else {
                Shopware.Feature.silence('V6_8_0_0', () => {
                    this.emitLoadingChange(true);
                });
            }

            return this.saveAndReload(() =>
                this.orderService
                    .addPromotionToOrder(this.order.id, this.order.versionId, code)
                    .then(this.handlePromotionResponse.bind(this))
                    .catch(this.handleError.bind(this)),
            );
        },

        handlePromotionResponse(response) {
            this.emitEntityData();
            Shopware.Store.get('swOrderDetail').setLoading(['recalculation', false]);

            if (typeof response?.data?.errors !== 'object') {
                return;
            }

            const [errors, promotionErrors] = (
                Array.isArray(response.data.errors) ? response.data.errors : Object.values(response.data.errors)
            ).reduce(
                ([general, promotion], e) => {
                    return ['promotion-discount-deleted', 'promotion-discount-added'].includes(e.messageKey)
                        ? [general, [...promotion, e]]
                        : [[...general, e], promotion];
                },
                [[], []],
            );

            this.promotionUpdates = promotionErrors;
            response.data.errors = errors;

            if (this.swOrderDetailHandleCartErrors) {
                this.swOrderDetailHandleCartErrors(response);
                return;
            }

            Object.values(response.data.errors).forEach((value) => {
                const message = getCartErrorMessage(value);

                switch (value.level) {
                    case 0: {
                        this.createNotificationInfo({
                            message,
                        });
                        break;
                    }

                    case 10: {
                        this.createNotificationWarning({
                            message,
                        });
                        break;
                    }

                    default: {
                        this.createNotificationError({
                            message,
                        });
                        break;
                    }
                }
            });
        },

        async onRemoveExistingCode(removedItem) {
            Shopware.Store.get('swOrderDetail').setLoading(['recalculation', true]);

            this.order.lineItems = this.order.lineItems.filter(
                (item) => item.type !== 'promotion' || item.promotionId !== removedItem.promotionId,
            );

            await this.saveAndRecalculate();
        },

        dismissPromotionUpdates() {
            this.promotionUpdates = [];
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement
         */
        getLineItemByPromotionCode(code) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-order-promotion-field.getLineItemByPromotionCode() is deprecated. Will be removed without replacement.',
            );

            return this.order.lineItems.find((item) => {
                return item.type === 'promotion' && item.payload.code === code;
            });
        },
    },
};
