import template from './sw-product-deliverability-downloadable-form.html.twig';
import readDeprecatedComputed from 'src/core/helper/read-deprecated-computed.helper';
import './sw-product-deliverability-downloadable-form.scss';

const { Mixin } = Shopware;
const { mapPropertyErrors } = Shopware.Component.getComponentHelper();

/*
 * @sw-package inventory
 * @private
 */
export default {
    template,

    inject: ['feature'],

    mixins: [Mixin.getByName('placeholder')],

    props: {
        disabled: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    data() {
        return {
            enteredStock: null,
            enteredOrderQuantity: null,
            showOrderQuantitySetting: false,
        };
    },

    computed: {
        product() {
            return Shopware.Store.get('swProductDetail').product;
        },

        parentProduct() {
            return Shopware.Store.get('swProductDetail').parentProduct;
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement, the product detail page always shows all tabs, cards and fields since the advanced mode was removed
         */
        showModeSetting() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-product-deliverability-downloadable-form.showModeSetting is deprecated. Will be removed without replacement.',
            );

            return Shopware.Store.get('swProductDetail').showModeSetting;
        },

        /**
         * @private
         * @deprecated tag:v6.8.0 - Will be removed with `showModeSetting`
         *
         * Reads `showModeSetting` for core with its deprecation silenced,
         * so an override of it keeps working.
         */
        deprecatedShowModeSetting() {
            return readDeprecatedComputed('V6_8_0_0', this, 'showModeSetting');
        },

        showStockSetting() {
            if (this.product.isCloseout !== null || !this.parentProduct?.id) {
                return this.product.isCloseout;
            }

            return this.parentProduct.isCloseout;
        },

        isLimitedToOneUnit() {
            return (
                (this.getInheritedValue('minPurchase') ?? 1) === 1 &&
                (this.getInheritedValue('purchaseSteps') ?? 1) === 1 &&
                this.getInheritedValue('maxPurchase') === 1
            );
        },

        ...mapPropertyErrors('product', [
            'stock',
            'deliveryTimeId',
            'isCloseout',
            'maxPurchase',
            'purchaseSteps',
            'minPurchase',
        ]),
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            if (typeof this.product.stock === 'undefined') {
                this.product.stock = 0;
            }

            this.showOrderQuantitySetting = !this.isLimitedToOneUnit;
        },

        onSwitchInput(enabled) {
            if (enabled === false) {
                this.enteredStock = this.product.stock;
                this.product.stock = this.product.getOrigin().stock ?? 0;

                return;
            }

            if (this.enteredStock !== null) {
                this.product.stock = this.enteredStock;
            }
        },

        onOrderQuantitySwitchInput(enabled) {
            this.showOrderQuantitySetting = enabled;

            if (enabled === false) {
                this.enteredOrderQuantity = this.getOrderQuantity();
                this.setOrderQuantity({ minPurchase: 1, purchaseSteps: 1, maxPurchase: 1 });

                return;
            }

            if (this.enteredOrderQuantity) {
                this.setOrderQuantity(this.enteredOrderQuantity);
            }
        },

        getOrderQuantity() {
            return Shopware.Utils.object.pick(this.product, ['minPurchase', 'purchaseSteps', 'maxPurchase']);
        },

        setOrderQuantity({ minPurchase, purchaseSteps, maxPurchase }) {
            this.product.minPurchase = minPurchase;
            this.product.purchaseSteps = purchaseSteps;
            this.product.maxPurchase = maxPurchase;
        },

        getInheritedValue(field) {
            if (!this.parentProduct?.id) {
                return this.product[field];
            }

            return this.product[field] ?? this.parentProduct[field];
        },
    },
};
