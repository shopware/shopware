/*
 * @sw-package inventory
 */

import template from './sw-product-category-form.html.twig';
import readDeprecatedComputed from 'src/core/helper/read-deprecated-computed.helper';
import './sw-product-category-form.scss';

const { Context, Mixin } = Shopware;
const { EntityCollection, Criteria } = Shopware.Data;
const { mapPropertyErrors } = Shopware.Component.getComponentHelper();

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: ['repositoryFactory', 'systemConfigApiService', 'feature'],

    mixins: [Mixin.getByName('notification')],

    props: {
        allowEdit: {
            type: Boolean,
            required: false,
            default: true,
        },
    },

    data() {
        return {
            displayVisibilityDetail: false,
            multiSelectVisible: true,
            salesChannel: null,
            defaultVisibility: 30,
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

        isChild() {
            return Shopware.Store.get('swProductDetail').isChild;
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement, the product detail page always shows all tabs, cards and fields since the advanced mode was removed
         */
        showModeSetting() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-product-category-form.showModeSetting is deprecated. Will be removed without replacement.',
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

        ...mapPropertyErrors('product', ['tags', 'active']),

        hasSelectedVisibilities() {
            if (this.product && this.product.visibilities) {
                return this.product.visibilities.length > 0;
            }
            return false;
        },

        productVisibilityRepository() {
            return this.repositoryFactory.create(this.product.visibilities.entity);
        },

        salesChannelRepository() {
            return this.repositoryFactory.create('sales_channel');
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            this.salesChannel = new EntityCollection(
                '/sales-channel',
                'sales_channel',
                Shopware.Context.api,
                new Criteria(1, 25),
            );
        },

        displayAdvancedVisibility() {
            this.displayVisibilityDetail = true;
        },

        closeAdvancedVisibility() {
            this.displayVisibilityDetail = false;
        },

        visibilitiesRemoveInheritanceFunction(newValue) {
            newValue.forEach(({ productVersionId, salesChannelId, salesChannel, visibility }) => {
                const visibilities = this.productVisibilityRepository.create(Context.api);

                Object.assign(visibilities, {
                    productId: this.product.id,
                    productVersionId,
                    salesChannelId,
                    salesChannel,
                    visibility,
                });

                this.product.visibilities.push(visibilities);
            });

            this.$refs.productVisibilitiesInheritance.forceInheritanceRemove = true;

            return this.product.visibilities;
        },
    },
};
