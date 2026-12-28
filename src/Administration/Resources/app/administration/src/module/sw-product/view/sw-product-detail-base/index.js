/*
 * @sw-package inventory
 */

import Criteria from 'src/core/data/criteria.data';
import template from './sw-product-detail-base.html.twig';
import readDeprecatedComputed from 'src/core/helper/read-deprecated-computed.helper';
import './sw-product-detail-base.scss';

const { Context, Utils, Mixin } = Shopware;
const { isEmpty } = Utils.types;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: [
        'feature',
        'repositoryFactory',
        'acl',
        'mediaDefaultFolderService',
    ],

    mixins: [Mixin.getByName('notification')],

    props: {
        productId: {
            type: String,
            required: false,
            default: null,
        },
    },

    data() {
        return {
            showMediaModal: false,
            mediaDefaultFolderId: null,
        };
    },

    computed: {
        product() {
            return Shopware.Store.get('swProductDetail').product;
        },

        isDownloadExternallyManaged() {
            return Shopware.Store.get('swProductDetail').isDownloadExternallyManaged;
        },

        parentProduct() {
            return Shopware.Store.get('swProductDetail').parentProduct;
        },

        customFieldSets() {
            return Shopware.Store.get('swProductDetail').customFieldSets;
        },

        loading() {
            return Shopware.Store.get('swProductDetail').loading;
        },

        isLoading() {
            return Shopware.Store.get('swProductDetail').isLoading;
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement, the product detail page always shows all tabs, cards and fields since the advanced mode was removed
         */
        showModeSetting() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-product-detail-base.showModeSetting is deprecated. Will be removed without replacement.',
            );

            return true;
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

        /**
         * @deprecated tag:v6.8.0 - Will be removed, use `productType` instead.
         */
        productStates() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-product-detail-base.productStates is deprecated. Will be removed, use `productType` instead.',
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

        isDownloadCardVisible() {
            // @deprecated tag:v6.8.0 - Will be removed, product states are replaced by the product type
            if (!Shopware.Feature.isActive('V6_8_0_0')) {
                return this.productType === 'digital' || this.deprecatedProductStates.includes('is-download');
            }

            return this.productType === 'digital';
        },

        mediaFormVisible() {
            return (
                !this.loading.product && !this.loading.parentProduct && !this.loading.customFieldSets && !this.loading.media
            );
        },

        productMediaRepository() {
            return this.repositoryFactory.create(this.product.media.entity);
        },

        /** @deprecated tag:v6.8.0 - Will be removed, use mediaDefaultFolderService.getDefaultFolderId() instead. */
        mediaDefaultFolderRepository() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-product-detail-base.mediaDefaultFolderRepository is deprecated. ' +
                    'Will be removed, use mediaDefaultFolderService.getDefaultFolderId() instead.',
            );

            return this.repositoryFactory.create('media_default_folder');
        },

        /** @deprecated tag:v6.8.0 - Will be removed, use mediaDefaultFolderService.getDefaultFolderId() instead. */
        mediaDefaultFolderCriteria() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-product-detail-base.mediaDefaultFolderCriteria is deprecated. ' +
                    'Will be removed, use mediaDefaultFolderService.getDefaultFolderId() instead.',
            );

            const criteria = new Criteria(1, 1);

            criteria.addAssociation('folder');
            criteria.addFilter(Criteria.equals('entity', 'product'));

            return criteria;
        },
    },

    watch: {
        product() {},
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            this.getMediaDefaultFolderId().then((mediaDefaultFolderId) => {
                this.mediaDefaultFolderId = mediaDefaultFolderId;
            });
        },

        onDownloadExternalManagementChange(value) {
            Shopware.Store.get('swProductDetail').isDownloadExternallyManaged = value;
            const errorPath = `product.${this.product.id}.downloads`;

            if (value) {
                const error = Shopware.Store.get('error').getApiError(this.product, 'downloads');

                if (error?.code === 'SW_PRODUCT_DOWNLOADS_EXTERNAL_MANAGEMENT_REQUIRED') {
                    Shopware.Store.get('error').removeApiError(errorPath);
                }
                return;
            }

            if (this.productType === 'digital' && !this.product.downloads?.length) {
                this.showRequiredDownloadsError();
            }
        },

        showRequiredDownloadsError() {
            Shopware.Store.get('error').addApiError({
                expression: `product.${this.product.id}.downloads`,
                error: new Shopware.Classes.ShopwareError({
                    code: 'SW_PRODUCT_DOWNLOADS_EXTERNAL_MANAGEMENT_REQUIRED',
                    detail: this.$t('sw-product.detailBase.downloadsExternalManagementRequired'),
                }),
            });
        },

        /**
         * @deprecated tag:v6.9.0 - Will be removed without replacement, the product detail page always shows all tabs, cards and fields since the advanced mode was removed
         */
        showProductCard(key) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_9_0_0',
                'sw-product-detail-base.showProductCard() is deprecated. Will be removed without replacement.',
            );

            return Shopware.Feature.silence('V6_9_0_0', () => Shopware.Store.get('swProductDetail').showProductCard(key));
        },

        /**
         * @private
         * @deprecated tag:v6.9.0 - Will be removed with `showProductCard()`
         *
         * Calls `showProductCard()` for the template with its deprecation silenced,
         * so an override of it keeps working.
         */
        deprecatedShowProductCard(key) {
            return Shopware.Feature.silence('V6_9_0_0', () => this.showProductCard(key));
        },

        getMediaDefaultFolderId() {
            return this.mediaDefaultFolderService.getDefaultFolderId('product');
        },

        mediaRemoveInheritanceFunction(newValue) {
            newValue.forEach(({ id, mediaId, position }) => {
                const media = this.productMediaRepository.create(Context.api);
                Object.assign(media, {
                    mediaId,
                    position,
                    productId: this.product.id,
                });
                if (this.parentProduct.coverId === id) {
                    this.product.coverId = media.id;
                }

                this.product.media.push(media);
            });

            this.$refs.productMediaInheritance.forceInheritanceRemove = true;

            return this.product.media;
        },

        mediaRestoreInheritanceFunction() {
            this.$refs.productMediaInheritance.forceInheritanceRemove = false;
            this.product.coverId = null;

            this.product.media.getIds().forEach((mediaId) => {
                this.product.media.remove(mediaId);
            });

            return this.product.media;
        },

        onOpenMediaModal() {
            this.showMediaModal = true;
        },

        onCloseMediaModal() {
            this.showMediaModal = false;
        },

        onOpenDownloadMediaModal() {
            this.showDownloadMediaModal = true;
        },

        onCloseDownloadMediaModal() {
            this.showDownloadMediaModal = false;
        },

        onAddMedia(media) {
            if (isEmpty(media)) {
                return;
            }

            media.forEach((item) => {
                this.addMedia(item).catch(({ fileName }) => {
                    this.createNotificationError({
                        message: this.$t('sw-product.mediaForm.errorMediaItemDuplicated', { fileName }, 0),
                    });
                });
            });
        },

        addMedia(media) {
            if (this.isExistingMedia(media)) {
                return Promise.reject(media);
            }

            const newMedia = this.productMediaRepository.create(Context.api);
            newMedia.mediaId = media.id;
            newMedia.media = {
                url: media.url,
                id: media.id,
            };

            if (isEmpty(this.product.media) && !this.isSpatial(newMedia)) {
                this.setMediaAsCover(newMedia);
            }

            this.product.media.add(newMedia);

            return Promise.resolve();
        },

        /**
         * @experimental stableVersion:v6.8.0 feature:SPATIAL_BASES
         */
        isSpatial(productMedia) {
            if (productMedia.media?.fileExtension === 'glb') {
                return true;
            }
            // we need to check the media url since media.fileExtension is set directly after upload
            return !!productMedia.media?.url?.endsWith('.glb');
        },

        isExistingMedia(media) {
            return this.product.media.some(({ id, mediaId }) => {
                return id === media.id || mediaId === media.id;
            });
        },

        setMediaAsCover(media) {
            media.position = 0;
            this.product.coverId = media.id;
        },
    },
};
