/*
 * @sw-package inventory
 */

import template from './sw-product-deliverability-form.html.twig';
import readDeprecatedComputed from 'src/core/helper/read-deprecated-computed.helper';

const { Mixin } = Shopware;
const { mapPropertyErrors } = Shopware.Component.getComponentHelper();

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: ['feature'],

    mixins: [Mixin.getByName('placeholder')],

    props: {
        allowEdit: {
            type: Boolean,
            required: false,
            default: true,
        },
    },

    computed: {
        product() {
            return Shopware.Store.get('swProductDetail').product;
        },

        parentProduct() {
            return Shopware.Store.get('swProductDetail').parentProduct;
        },

        loading() {
            return Shopware.Store.get('swProductDetail').loading;
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement, the product detail page always shows all tabs, cards and fields since the advanced mode was removed
         */
        showModeSetting() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-product-deliverability-form.showModeSetting is deprecated. Will be removed without replacement.',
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

        ...mapPropertyErrors('product', [
            'stock',
            'deliveryTimeId',
            'isCloseout',
            'maxPurchase',
            'purchaseSteps',
            'minPurchase',
            'shippingFree',
            'restockTime',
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
        },
    },
};
