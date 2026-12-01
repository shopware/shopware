import type { PropType } from 'vue';
import useNotification from 'src/app/composables/use-notification';
import {
    convertSubRipFiles,
    getLanguageName,
    getLanguageOptions,
    isSubRipFile,
    getVideoCaptions,
    guessLanguage,
    loadFolderPaths,
    saveVideoCaptions,
    type CaptionLanguageOption,
} from 'src/app/service/video-caption.service';
import template from './sw-media-modal-caption-link.html.twig';
import './sw-media-modal-caption-link.scss';

const { Criteria } = Shopware.Data;

const VIDEO_LIMIT = 500;
// Twice the 40px tile, so the image stays sharp on high-density screens
const THUMBNAIL_MIN_WIDTH = 80;

/**
 * @sw-package discovery
 *
 * Links a caption file to a video: pick the video, then the language the captions are in.
 *
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['repositoryFactory'],

    emits: ['modal-close', 'caption-linked'],

    props: {
        captionFile: {
            type: Object as PropType<Entity<'media'>>,
            required: true,
        },
    },

    data(): {
        term: string;
        videos: Entity<'media'>[];
        folderPaths: Map<string | null, string>;
        coverUrls: Record<string, string>;
        selectedVideoId: string | null;
        language: string | null;
        isLoading: boolean;
        isSaving: boolean;
        showConvertConfirm: boolean;
    } {
        return {
            term: '',
            videos: [],
            folderPaths: new Map(),
            coverUrls: {},
            selectedVideoId: null,
            language: null,
            isLoading: false,
            isSaving: false,
            showConvertConfirm: false,
        };
    },

    computed: {
        locale(): string {
            return Shopware.Store.get('session').currentLocale ?? 'en-GB';
        },

        // Videos the caption file is named after first, then by name
        visibleVideos(): Entity<'media'>[] {
            const term = this.term.trim().toLowerCase();
            const captionName = this.captionFile.fileName ?? '';
            const matches = (video: Entity<'media'>): boolean => {
                return !!video.fileName && captionName.startsWith(video.fileName);
            };

            return this.videos
                .filter((video) => this.fullName(video).toLowerCase().includes(term))
                .sort((a, b) => Number(matches(b)) - Number(matches(a)) || this.fullName(a).localeCompare(this.fullName(b)));
        },

        selectedVideo(): Entity<'media'> | null {
            return this.videos.find((video) => video.id === this.selectedVideoId) ?? null;
        },

        languageOptions(): CaptionLanguageOption[] {
            const taken = getVideoCaptions(this.selectedVideo).map((caption) => caption.language);

            return getLanguageOptions(this.locale).filter((option) => !taken.includes(option.value));
        },

        convertConfirmText(): string {
            return this.$t('sw-media.captions.convert.text', { names: this.fullName(this.captionFile) }, 1);
        },

        canLink(): boolean {
            return !!this.selectedVideo && !!this.language && !this.isSaving;
        },
    },

    created(): void {
        this.createdComponent();
    },

    methods: {
        createdComponent(): void {
            void this.loadVideos();
        },

        async loadVideos(): Promise<void> {
            this.isLoading = true;

            const criteria = new Criteria(1, VIDEO_LIMIT);
            criteria.addFilter(Criteria.contains('mimeType', 'video/'));
            criteria.addSorting(Criteria.sort('fileName', 'ASC'));

            try {
                const [videos, folderPaths] = await Promise.all([
                    this.repositoryFactory.create('media').search(criteria, Shopware.Context.api),
                    loadFolderPaths(this.$t('sw-media.index.rootFolderName')),
                ]);

                this.videos = [...videos];
                this.folderPaths = folderPaths;
                this.coverUrls = await this.loadCoverUrls(this.videos);
            } catch {
                useNotification().createNotificationError({
                    message: this.$t('sw-media.captions.notificationLoadError'),
                });
            } finally {
                this.isLoading = false;
            }
        },

        /** Loads the cover images of all videos with one search and returns their URLs by video id */
        async loadCoverUrls(videos: Entity<'media'>[]): Promise<Record<string, string>> {
            const coverIdByVideoId = new Map<string, string>();

            videos.forEach((video) => {
                const metaData = video.metaData as { video?: { coverMediaId?: unknown } } | null | undefined;
                const coverMediaId = metaData?.video?.coverMediaId;

                if (typeof coverMediaId === 'string') {
                    coverIdByVideoId.set(video.id, coverMediaId);
                }
            });

            if (coverIdByVideoId.size === 0) {
                return {};
            }

            const coverIds = [...new Set(coverIdByVideoId.values())];
            const criteria = new Criteria(1, coverIds.length);
            criteria.setIds(coverIds);
            criteria.addAssociation('thumbnails');

            const covers = await this.repositoryFactory.create('media').search(criteria, Shopware.Context.api);
            const urlByCoverId = new Map<string, string>();

            covers.forEach((cover) => {
                const smallestThumbnail = [...(cover.thumbnails ?? [])]
                    .filter((thumbnail) => thumbnail.width >= THUMBNAIL_MIN_WIDTH && !!thumbnail.url)
                    .sort((a, b) => a.width - b.width)[0];
                const url = smallestThumbnail?.url ?? cover.url;

                if (url) {
                    urlByCoverId.set(cover.id, url);
                }
            });

            const coverUrls: Record<string, string> = {};

            coverIdByVideoId.forEach((coverId, videoId) => {
                const url = urlByCoverId.get(coverId);

                if (url) {
                    coverUrls[videoId] = url;
                }
            });

            return coverUrls;
        },

        fullName(video: Entity<'media'>): string {
            return `${video.fileName ?? ''}.${video.fileExtension ?? ''}`;
        },

        // The media fragment makes browsers paint the first frame instead of an empty box
        previewUrl(video: Entity<'media'>): string {
            return `${video.url}#t=0.001`;
        },

        folderPath(video: Entity<'media'>): string {
            return this.folderPaths.get(video.mediaFolderId ?? null) ?? '';
        },

        onSearchTermChange(term: string): void {
            this.term = term;
        },

        /** Picking a video fills the language from the file name, if that video does not have it yet */
        selectVideo(video: Entity<'media'>): void {
            this.selectedVideoId = video.id;

            const isFree = (language: string | null): boolean => {
                return !!language && this.languageOptions.some((option) => option.value === language);
            };

            if (!isFree(this.language)) {
                this.language = null;
            }

            const guess = guessLanguage(this.captionFile.fileName ?? '');

            if (!this.language && isFree(guess)) {
                this.language = guess;
            }
        },

        closeModal(): void {
            this.$emit('modal-close');
        },

        /** A SubRip file is only linked as a WebVTT copy, so the merchant is asked before one is created */
        async linkToVideo(): Promise<void> {
            if (!this.canLink) {
                return;
            }

            if (isSubRipFile(this.captionFile)) {
                this.showConvertConfirm = true;

                return;
            }

            await this.saveLink(this.captionFile.id);
        },

        onCancelConvert(): void {
            this.showConvertConfirm = false;
        },

        async onConfirmConvert(): Promise<void> {
            this.showConvertConfirm = false;
            this.isSaving = true;

            let convertedId: string | undefined;

            try {
                convertedId = (await convertSubRipFiles([this.captionFile.id])).get(this.captionFile.id);
            } catch {
                convertedId = undefined;
            }

            if (!convertedId) {
                useNotification().createNotificationError({
                    message: this.$t('sw-media.captions.convert.error'),
                });
                this.isSaving = false;

                return;
            }

            await this.saveLink(convertedId);
        },

        async saveLink(captionMediaId: string): Promise<void> {
            const video = this.selectedVideo;
            const language = this.language;

            if (!video || !language) {
                return;
            }

            const captions = getVideoCaptions(video);

            this.isSaving = true;

            try {
                await saveVideoCaptions(video.id, [
                    ...captions,
                    { mediaId: captionMediaId, language, label: null, default: captions.length === 0 },
                ]);

                useNotification().createNotificationSuccess({
                    message: this.$t('sw-media.captions.notificationLinked', {
                        language: getLanguageName(language, this.locale),
                        video: this.fullName(video),
                    }),
                });

                this.$emit('caption-linked');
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
