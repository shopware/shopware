import { findLinkedVideo, getLanguageName, getVideoCaptions, isCaptionFile } from 'src/app/service/video-caption.service';
import template from './sw-media-modal-delete.html.twig';
import './sw-media-modal-delete.scss';

const { Context, Mixin, Filter } = Shopware;

/**
 * @status ready
 * @description The <u>sw-media-modal-delete</u> component is used to validate the delete action.
 * @sw-package discovery
 * @example-type code-only
 * @component-example
 * <sw-media-modal-delete :itemsToDelete="[items]">
 * </sw-media-modal-delete>
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: ['repositoryFactory'],

    emits: ['media-delete-modal-close', 'media-delete-modal-items-delete'],

    mixins: [Mixin.getByName('notification')],

    props: {
        itemsToDelete: {
            required: true,
            type: Array,
            validator(value) {
                return value.length !== 0;
            },
        },
    },

    data() {
        return {
            mediaItems: [],
            folders: [],
            notificationId: null,
            linkedCaptionVideo: null,
        };
    },

    computed: {
        mediaRepository() {
            return this.repositoryFactory.create('media');
        },
        mediaFolderRepository() {
            return this.repositoryFactory.create('media_folder');
        },
        mediaNameFilter() {
            return Filter.getByName('mediaName');
        },

        snippets() {
            if (this.mediaItems.length > 0 && this.folders.length > 0) {
                return {
                    successOverall: 'global.sw-media-modal-delete.notification.successOverall.message.mediaAndFolder',
                    errorOverall: this.$t('global.sw-media-modal-delete.notification.errorOverall.message.mediaAndFolder'),
                    modalTitle: this.$t('global.default.warning'),
                    deleteMessage: this.$t(
                        'global.sw-media-modal-delete.deleteMessage.mediaAndFolder',
                        {
                            mediaCount: this.mediaItems.length,
                            folderCount: this.folders.length,
                        },
                        this.itemsToDelete.length,
                    ),
                };
            }

            if (this.mediaItems.length > 0) {
                return {
                    successOverall: 'global.sw-media-modal-delete.notification.successOverall.message.media',
                    errorOverall: this.$t('global.sw-media-modal-delete.notification.errorOverall.message.media'),
                    modalTitle: this.linkedCaptionVideo
                        ? this.$t('global.sw-media-modal-delete.captionFile.title')
                        : this.$t('global.default.warning'),
                    deleteMessage: this.$t(
                        'global.sw-media-modal-delete.deleteMessage.media',
                        {
                            name: this.mediaNameFilter(this.mediaItems[0]),
                            count: this.mediaItems.length,
                        },
                        this.mediaItems.length,
                    ),
                };
            }

            return {
                successOverall: 'global.sw-media-modal-delete.notification.successOverall.message.folder',
                errorOverall: this.$t('global.sw-media-modal-delete.notification.errorOverall.message.folder'),
                modalTitle: this.$t('global.default.warning'),
                deleteMessage: this.$t(
                    'global.sw-media-modal-delete.deleteMessage.folder',
                    {
                        name: this.folders[0].name,
                        count: this.folders.length,
                    },
                    this.folders.length,
                ),
            };
        },

        mediaQuickInfo() {
            const usedMediaItem = this.mediaItems.length === 1 && this._checkInUsage(this.mediaItems[0]);
            return usedMediaItem ? this.mediaItems[0] : null;
        },

        mediaInUsages() {
            if (this.mediaItems.length <= 1) return [];

            return this.mediaItems.filter((mediaItem) => this._checkInUsage(mediaItem));
        },

        mediaIds() {
            return this.mediaItems.map((mediaItem) => mediaItem.id);
        },

        captionFileWarning() {
            if (!this.linkedCaptionVideo) {
                return null;
            }

            const { video, caption } = this.linkedCaptionVideo;
            const isLastCaption = getVideoCaptions(video).length <= 1;
            const locale = Shopware.Store.get('session').currentLocale ?? 'en-GB';

            return {
                keypath: isLastCaption
                    ? 'global.sw-media-modal-delete.captionFile.messageLastCaption'
                    : 'global.sw-media-modal-delete.captionFile.message',
                video: `${video.fileName}.${video.fileExtension}`,
                language: getLanguageName(caption.language, locale),
            };
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            this.mediaItems = this.itemsToDelete.filter((item) => {
                return item.getEntityName() === 'media';
            });

            this.folders = this.itemsToDelete.filter((item) => {
                return item.getEntityName() === 'media_folder';
            });

            Shopware.ExtensionAPI.publishData({
                id: 'sw-media-modal-delete__mediaIds',
                path: 'mediaIds',
                scope: this,
            });

            this.loadLinkedCaptionVideo();
        },

        async loadLinkedCaptionVideo() {
            if (this.mediaItems.length !== 1 || !isCaptionFile(this.mediaItems[0])) {
                return;
            }

            try {
                this.linkedCaptionVideo = await findLinkedVideo(this.mediaItems[0].id);
            } catch {
                this.createNotificationError({
                    message: this.$t('global.sw-media-modal-delete.captionFile.loadError'),
                });
            }
        },

        closeDeleteModal(originalDomEvent) {
            this.$emit('media-delete-modal-close', { originalDomEvent });
        },

        getEntityRepository(entityName) {
            if (entityName === 'media') {
                return this.mediaRepository;
            }

            if (entityName === 'media_folder') {
                return this.mediaFolderRepository;
            }

            return null;
        },

        _deleteSelection(item) {
            const entityName = item.getEntityName();
            const repository = this.getEntityRepository(entityName);

            item.isLoading = true;

            return repository
                .delete(item.id, Context.api)
                .then(() => {
                    return true;
                })
                .catch(() => {
                    const isMedia = item.getEntityName() === 'media';
                    const errorSnippet = 'global.sw-media-modal-delete.notification.errorSingle.message';

                    const message = isMedia
                        ? this.$t(`${errorSnippet}.media`, { name: this.mediaNameFilter(item) }, 1)
                        : this.$t(`${errorSnippet}.folder`, { name: item.name }, 1);

                    this.createNotificationError({
                        message,
                    });

                    return false;
                })
                .finally(() => {
                    item.isLoading = false;
                });
        },

        async deleteSelection() {
            const deleteSelections = this.itemsToDelete.map((item) => {
                return this._deleteSelection(item).catch(() => false);
            });

            const deletions = await Promise.all(deleteSelections);

            const amounts = deletions.reduce(
                (acc, isSuccess) => {
                    acc.success = isSuccess ? (acc.success += 1) : acc.success;
                    acc.failure = isSuccess ? acc.failure : (acc.failure += 1);

                    return acc;
                },
                { success: 0, failure: 0 },
            );

            if (amounts.success > 0) {
                this.updateSuccessNotification(amounts.success, amounts.failure, deletions.length);
            }

            this.$emit('media-delete-modal-items-delete', {
                mediaIds: this.mediaItems.map((media) => {
                    return media.id;
                }),
                folderIds: this.folders.map((folder) => {
                    return folder.id;
                }),
            });
        },

        async updateSuccessNotification(successAmount, failureAmount, totalAmount) {
            const notification = {
                message: this.$t(
                    this.snippets.successOverall,
                    {
                        count: successAmount,
                        total: totalAmount,
                    },
                    successAmount,
                ),
                growl: successAmount + failureAmount === totalAmount,
            };

            if (this.notificationId !== null) {
                await Shopware.Store.get('notification').updateNotification({
                    uuid: this.notificationId,
                    ...notification,
                });

                if (successAmount + failureAmount === totalAmount) {
                    this.notificationId = null;
                }

                return;
            }

            const newNotificationId = await Shopware.Store.get('notification').createNotification({
                variant: 'success',
                ...notification,
            });

            if (successAmount + failureAmount < totalAmount) {
                this.notificationId = newNotificationId;
            }
        },

        _checkInUsage(mediaItem) {
            if (mediaItem.avatarUsers?.[0]) {
                return true;
            }

            const mediaAssociations = [
                'categories',
                'productMedia',
                'productDocumentTranslations',
                'productManufacturers',
                'mailTemplateMedia',
                'documentBaseConfigs',
                'paymentMethods',
                'shippingMethods',
                'cmsBlocks',
                'cmsSections',
                'cmsPages',
            ];

            return mediaAssociations.some((association) => {
                return (mediaItem[association]?.length ?? 0) > 0;
            });
        },
    },
};
