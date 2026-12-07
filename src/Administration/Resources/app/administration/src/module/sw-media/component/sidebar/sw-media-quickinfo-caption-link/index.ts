import type { PropType } from 'vue';
import useNotification from 'src/app/composables/use-notification';
import {
    findLinkedVideo,
    getLanguageName,
    getVideoCaptions,
    isSubRipFile,
    saveVideoCaptions,
    type LinkedVideo,
} from 'src/app/service/video-caption.service';
import template from './sw-media-quickinfo-caption-link.html.twig';
import './sw-media-quickinfo-caption-link.scss';

/**
 * @sw-package discovery
 *
 * The video a caption file is linked to, or the way to link it to one.
 *
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['acl'],

    emits: ['link-change'],

    props: {
        item: {
            type: Object as PropType<Entity<'media'>>,
            required: true,
        },

        editable: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    data(): { linked: LinkedVideo | null; isLoading: boolean; showLinkModal: boolean } {
        return {
            linked: null,
            isLoading: false,
            showLinkModal: false,
        };
    },

    computed: {
        canEdit(): boolean {
            return this.editable && this.acl.can('media.editor');
        },

        // Linking a SubRip file stores a WebVTT copy of it, which creates media
        canLink(): boolean {
            return this.acl.can('media.editor') && (!isSubRipFile(this.item) || this.acl.can('media.creator'));
        },

        locale(): string {
            return Shopware.Store.get('session').currentLocale ?? 'en-GB';
        },

        videoName(): string {
            return this.linked ? `${this.linked.video.fileName}.${this.linked.video.fileExtension}` : '';
        },

        // The media fragment makes browsers paint the first frame instead of an empty box
        videoPreviewUrl(): string {
            return this.linked?.video.url ? `${this.linked.video.url}#t=0.001` : '';
        },

        languageName(): string {
            return this.linked ? getLanguageName(this.linked.caption.language, this.locale) : '';
        },

        videoRoute(): { name: string; params: { folderId?: string } } {
            const folderId = this.linked?.video.mediaFolderId;

            return { name: 'sw.media.index', params: folderId ? { folderId } : {} };
        },
    },

    watch: {
        'item.id': {
            handler(): void {
                void this.loadLinkedVideo();
            },
        },
    },

    created(): void {
        this.createdComponent();
    },

    methods: {
        createdComponent(): void {
            void this.loadLinkedVideo();
        },

        async loadLinkedVideo(): Promise<void> {
            const captionMediaId = this.item.id;

            this.linked = null;
            this.isLoading = true;

            try {
                const linked = await findLinkedVideo(captionMediaId);

                if (captionMediaId !== this.item.id) {
                    return;
                }

                this.linked = linked;
                this.$emit('link-change', linked !== null);
            } catch {
                useNotification().createNotificationError({
                    message: this.$t('sw-media.captions.notificationLoadError'),
                });
            } finally {
                if (captionMediaId === this.item.id) {
                    this.isLoading = false;
                }
            }
        },

        openLinkModal(): void {
            this.showLinkModal = true;
        },

        closeLinkModal(): void {
            this.showLinkModal = false;
        },

        /** A SubRip file is linked as a WebVTT copy, which is shown instead of the file that stays unlinked */
        onLinked(captionMediaId: string): void {
            this.closeLinkModal();

            if (captionMediaId !== this.item.id) {
                Shopware.Utils.EventBus.emit('sw-media-library-item-created', captionMediaId as EntityKey<'media'>);

                return;
            }

            void this.loadLinkedVideo();
        },

        async onUnlink(): Promise<void> {
            if (!this.linked) {
                return;
            }

            const { video, caption } = this.linked;
            const remaining = getVideoCaptions(video).filter((entry) => entry.mediaId !== caption.mediaId);

            this.isLoading = true;

            try {
                await saveVideoCaptions(video.id, remaining);

                useNotification().createNotificationSuccess({
                    message: this.$t('sw-media.captions.notificationUnlinkedFromVideo', {
                        language: this.languageName,
                        video: this.videoName,
                    }),
                });

                await this.loadLinkedVideo();
            } catch {
                useNotification().createNotificationError({
                    message: this.$t('sw-media.captions.notificationSaveError'),
                });
            } finally {
                this.isLoading = false;
            }
        },
    },
});
