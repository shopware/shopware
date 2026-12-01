import type { PropType } from 'vue';
import useNotification from 'src/app/composables/use-notification';
import {
    getLanguageName,
    getLanguageOptions,
    getVideoCaptions,
    saveVideoCaptions,
    type CaptionLanguageOption,
    type VideoCaption,
} from 'src/app/service/video-caption.service';
import template from './sw-media-modal-caption-details.html.twig';
import './sw-media-modal-caption-details.scss';

/**
 * @sw-package discovery
 *
 * Language, label and default flag of one caption file linked to a video.
 *
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    emits: ['modal-close'],

    props: {
        video: {
            type: Object as PropType<Entity<'media'>>,
            required: true,
        },

        caption: {
            type: Object as PropType<VideoCaption>,
            required: true,
        },

        file: {
            type: Object as PropType<Entity<'media'> | null>,
            required: false,
            default: null,
        },
    },

    data(): { language: string; label: string; isDefault: boolean; isSaving: boolean } {
        return {
            language: this.caption.language,
            label: this.caption.label ?? '',
            isDefault: this.caption.default,
            isSaving: false,
        };
    },

    computed: {
        locale(): string {
            return Shopware.Store.get('session').currentLocale ?? 'en-GB';
        },

        languageOptions(): CaptionLanguageOption[] {
            const options = getLanguageOptions(this.locale);

            if (options.some((option) => option.value === this.caption.language)) {
                return options;
            }

            // Captions set through the API can carry a language tag the list does not offer, like "pt-BR"
            return [
                {
                    id: this.caption.language,
                    value: this.caption.language,
                    label: getLanguageName(this.caption.language, this.locale),
                },
                ...options,
            ];
        },

        otherCaptions(): VideoCaption[] {
            return getVideoCaptions(this.video).filter((caption) => caption.mediaId !== this.caption.mediaId);
        },

        isLanguageTaken(): boolean {
            return this.otherCaptions.some((caption) => caption.language === this.language);
        },

        languageError(): { detail: string } | null {
            if (!this.isLanguageTaken) {
                return null;
            }

            return {
                detail: this.$t('sw-media.captions.detailsModal.errorLanguageTaken', {
                    language: getLanguageName(this.language, this.locale),
                }),
            };
        },

        title(): string {
            return this.$t('sw-media.captions.detailsModal.title', {
                language: getLanguageName(this.caption.language, this.locale),
            });
        },

        languageName(): string {
            return getLanguageName(this.language, this.locale);
        },

        fileName(): string {
            return this.file ? `${this.file.fileName}.${this.file.fileExtension}` : '';
        },

        // The only caption of a video is always its default
        canChangeDefault(): boolean {
            return this.otherCaptions.length > 0;
        },
    },

    methods: {
        closeModal(): void {
            this.$emit('modal-close');
        },

        async onSave(): Promise<void> {
            if (this.isLanguageTaken || !this.language) {
                return;
            }

            const captions = getVideoCaptions(this.video).map((caption) => {
                if (caption.mediaId !== this.caption.mediaId) {
                    return { ...caption, default: this.isDefault ? false : caption.default };
                }

                return {
                    ...caption,
                    language: this.language,
                    label: this.label.trim() || null,
                    default: this.isDefault,
                };
            });

            this.isSaving = true;

            try {
                await saveVideoCaptions(this.video.id, captions);

                useNotification().createNotificationSuccess({
                    message: this.$t('sw-media.captions.notificationSaved'),
                });

                this.closeModal();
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
