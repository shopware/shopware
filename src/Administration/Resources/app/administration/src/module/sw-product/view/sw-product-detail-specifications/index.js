/*
 * @sw-package inventory
 */

import readDeprecatedComputed from 'src/core/helper/read-deprecated-computed.helper';
import template from './sw-product-detail-specifications.html.twig';

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: ['acl', 'feature', 'repositoryFactory'],

    data() {
        return {
            showMediaModal: false,
        };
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

        isLoading() {
            return Shopware.Store.get('swProductDetail').isLoading;
        },

        customFieldSets() {
            return Shopware.Store.get('swProductDetail').customFieldSets;
        },

        showModeSetting() {
            return Shopware.Store.get('swProductDetail').showModeSetting;
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed, use `productType` instead.
         */
        productStates() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-product-detail-specifications.productStates is deprecated. Will be removed, use `productType` instead.',
            );

            return Shopware.Store.get('swProductDetail').productStates;
        },

        /**
         * @private
         * @deprecated tag:v6.8.0 - Will be removed with `productStates`
         *
         * Reads `productStates` for core with its deprecation silenced,
         * so an override of it keeps working.
         */
        deprecatedProductStates() {
            return readDeprecatedComputed('V6_8_0_0', this, 'productStates');
        },

        productType() {
            return Shopware.Store.get('swProductDetail').productType;
        },

        isDigitalProduct() {
            // @deprecated tag:v6.8.0 - Will be removed, product states are replaced by the product type
            if (!Shopware.Feature.isActive('V6_8_0_0')) {
                return this.productType === 'digital' || this.deprecatedProductStates.includes('is-download');
            }

            return this.productType === 'digital';
        },

        customFieldsExists() {
            return !this.customFieldSets.length <= 0;
        },

        showCustomFieldsCard() {
            return this.showProductCard('custom_fields') && !this.isLoading && this.customFieldsExists;
        },
    },

    methods: {
        showProductCard(key) {
            return Shopware.Store.get('swProductDetail').showProductCard(key);
        },
    },
};
