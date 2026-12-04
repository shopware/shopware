/**
 * @private
 * @sw-package discovery
 */
export default {
    computed: {
        isProductPage() {
            return this.cmsPageState?.currentPage?.type ?? '' === Shopware.Constants.CMS.PAGE_TYPES.PRODUCT_DETAIL;
        },
    },

    methods: {
        createdComponent() {
            this.initElementConfig('manufacturer-logo');

            if (this.isProductPage && !this.element?.translated?.config?.media && !this.element?.data?.media) {
                this.element.config.media.source = 'mapped';
                this.element.config.media.value = 'product.manufacturer.media';
            }
        },
    },
};
