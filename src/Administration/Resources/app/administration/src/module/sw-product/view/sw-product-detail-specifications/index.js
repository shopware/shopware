/*
 * @sw-package inventory
 */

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

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement, the product detail page always shows all tabs, cards and fields since the advanced mode was removed
         */
        showModeSetting() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-product-detail-specifications.showModeSetting is deprecated. Will be removed without replacement.',
            );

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

        productType() {
            return Shopware.Store.get('swProductDetail').productType;
        },

        isDigitalProduct() {
            return this.productType === 'digital' || this.productStates.includes('is-download');
        },

        customFieldsExists() {
            return !this.customFieldSets.length <= 0;
        },

        showCustomFieldsCard() {
            return !this.isLoading && this.customFieldsExists;
        },
    },

    methods: {
        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement, the product detail page always shows all tabs, cards and fields since the advanced mode was removed
         */
        showProductCard(key) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-product-detail-specifications.showProductCard() is deprecated. Will be removed without replacement.',
            );

            return Shopware.Feature.silence('V6_8_0_0', () => Shopware.Store.get('swProductDetail').showProductCard(key));
        },
    },
};
