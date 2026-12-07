import type { PropType } from 'vue';
import useNotification from 'src/app/composables/use-notification';
import {
    getLanguageName,
    getVideoCaptions,
    saveVideoCaptions,
    sortVideoCaptions,
    type VideoCaption,
} from 'src/app/service/video-caption.service';
import template from './sw-media-quickinfo-captions.html.twig';
import './sw-media-quickinfo-captions.scss';

const { Criteria } = Shopware.Data;

/**
 * @sw-package discovery
 *
 * The captions of a video in the media sidebar: one row per linked caption file, the default first.
 *
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['repositoryFactory', 'acl'],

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

    data(): {
        files: Record<string, Entity<'media'>>;
        showAddModal: boolean;
        editedCaption: VideoCaption | null;
        isSaving: boolean;
        isRefreshing: boolean;
        isLoadingFiles: boolean;
    } {
        return {
            files: {},
            showAddModal: false,
            editedCaption: null,
            isSaving: false,
            isRefreshing: false,
            isLoadingFiles: false,
        };
    },

    computed: {
        captions(): VideoCaption[] {
            return sortVideoCaptions(getVideoCaptions(this.item));
        },

        captionMediaIds(): string {
            return this.captions.map((caption) => caption.mediaId).join(',');
        },

        canEdit(): boolean {
            return this.editable && this.acl.can('media.editor');
        },

        // Captions are saved as a whole list, so a change made on outdated captions would undo the one before
        isBusy(): boolean {
            return this.isSaving || this.isRefreshing || this.isLoadingFiles;
        },

        locale(): string {
            return Shopware.Store.get('session').currentLocale ?? 'en-GB';
        },

        editedFile(): Entity<'media'> | null {
            return this.editedCaption ? (this.files[this.editedCaption.mediaId] ?? null) : null;
        },
    },

    watch: {
        item: {
            handler(): void {
                this.isRefreshing = false;
            },
        },

        captionMediaIds: {
            handler(): void {
                void this.loadFiles();
            },
        },
    },

    created(): void {
        this.createdComponent();
    },

    beforeUnmount(): void {
        this.beforeUnmountComponent();
    },

    methods: {
        createdComponent(): void {
            // eslint-disable-next-line @typescript-eslint/unbound-method -- Vue binds component methods
            Shopware.Utils.EventBus.on('sw-media-library-item-updated', this.onMediaItemUpdated);

            void this.loadFiles();
        },

        beforeUnmountComponent(): void {
            // eslint-disable-next-line @typescript-eslint/unbound-method -- Vue binds component methods
            Shopware.Utils.EventBus.off('sw-media-library-item-updated', this.onMediaItemUpdated);
        },

        async loadFiles(): Promise<void> {
            const ids = this.captions.map((caption) => caption.mediaId);

            if (ids.length === 0) {
                this.files = {};

                return;
            }

            const criteria = new Criteria(1, ids.length);
            criteria.setIds(ids);

            this.isLoadingFiles = true;

            try {
                const files = await this.repositoryFactory.create('media').search(criteria, Shopware.Context.api);

                this.files = Object.fromEntries(files.map((file) => [file.id, file]));
            } catch {
                useNotification().createNotificationError({
                    message: this.$t('sw-media.captions.notificationLoadError'),
                });
            } finally {
                this.isLoadingFiles = false;
            }
        },

        languageLine(caption: VideoCaption): string {
            return [getLanguageName(caption.language, this.locale), caption.label].filter(Boolean).join(' · ');
        },

        captionName(caption: VideoCaption): string {
            return caption.label || getLanguageName(caption.language, this.locale);
        },

        fileName(caption: VideoCaption): string {
            const file = this.files[caption.mediaId];

            return file ? `${file.fileName}.${file.fileExtension}` : '';
        },

        openAddModal(): void {
            if (this.isBusy) {
                return;
            }

            this.showAddModal = true;
        },

        closeAddModal(): void {
            this.showAddModal = false;
        },

        openDetails(caption: VideoCaption): void {
            if (!this.canEdit || this.isBusy) {
                return;
            }

            this.editedCaption = caption;
        },

        closeDetails(): void {
            this.editedCaption = null;
        },

        /** Saving captions reloads the video, until then `item` still holds the captions from before */
        onMediaItemUpdated(mediaId: string): void {
            if (mediaId === this.item.id) {
                this.isRefreshing = true;
            }
        },

        async onUnlink(caption: VideoCaption): Promise<void> {
            if (this.isBusy) {
                return;
            }

            const remaining = this.captions.filter((entry) => entry.mediaId !== caption.mediaId);

            this.isSaving = true;

            try {
                await saveVideoCaptions(this.item.id, remaining);

                useNotification().createNotificationSuccess({
                    message: this.$t('sw-media.captions.notificationUnlinked', { language: this.captionName(caption) }),
                });
            } catch {
                useNotification().createNotificationError({
                    message: this.$t('sw-media.captions.notificationSaveError'),
                });
            } finally {
                this.isSaving = false;
            }
        },
    },
});
