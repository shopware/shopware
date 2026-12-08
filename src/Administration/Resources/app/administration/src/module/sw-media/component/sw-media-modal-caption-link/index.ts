import type { PropType } from 'vue';
import useNotification from 'src/app/composables/use-notification';
import {
    convertSubRipFiles,
    findVideosNamedLike,
    getLanguageName,
    getLanguageOptions,
    isSubRipFile,
    getVideoCaptions,
    guessLanguage,
    loadFolderPaths,
    saveVideoCaptions,
    searchVideos,
    type CaptionLanguageOption,
} from 'src/app/service/video-caption.service';
import template from './sw-media-modal-caption-link.html.twig';
import './sw-media-modal-caption-link.scss';

const { Criteria } = Shopware.Data;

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
        suggestedVideos: Entity<'media'>[];
        page: number;
        hasMore: boolean;
        folderPaths: Map<string | null, string>;
        coverUrls: Record<string, string>;
        selectedVideo: Entity<'media'> | null;
        language: string | null;
        isLoading: boolean;
        isLoadingMore: boolean;
        isSaving: boolean;
        showConvertConfirm: boolean;
    } {
        return {
            term: '',
            videos: [],
            suggestedVideos: [],
            page: 1,
            hasMore: false,
            folderPaths: new Map(),
            coverUrls: {},
            selectedVideo: null,
            language: null,
            isLoading: false,
            isLoadingMore: false,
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
            const suggestedIds = this.suggestedVideos.map((video) => video.id);

            return [
                ...this.suggestedVideos,
                ...this.videos.filter((video) => !suggestedIds.includes(video.id)),
            ];
        },

        selectedVideoId(): string | null {
            return this.selectedVideo?.id ?? null;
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

        /** Loads the first page for the current search term, a newer search discards the result */
        async loadVideos(): Promise<void> {
            const term = this.term.trim();

            this.isLoading = true;

            try {
                const [page, suggestedVideos] = await Promise.all([
                    searchVideos(term, 1),
                    term === '' ? findVideosNamedLike(this.captionFile.fileName ?? '') : Promise.resolve([]),
                ]);

                if (term !== this.term.trim()) {
                    return;
                }

                this.videos = page.items;
                this.suggestedVideos = suggestedVideos;
                this.page = 1;
                this.hasMore = page.hasMore;

                await this.loadVideoDetails([...suggestedVideos, ...page.items]);
            } catch {
                useNotification().createNotificationError({
                    message: this.$t('sw-media.captions.notificationLoadError'),
                });
            } finally {
                if (term === this.term.trim()) {
                    this.isLoading = false;
                }
            }
        },

        async loadMoreVideos(): Promise<void> {
            const term = this.term.trim();

            this.isLoadingMore = true;

            try {
                const page = await searchVideos(term, this.page + 1);

                if (term !== this.term.trim()) {
                    return;
                }

                this.videos = [...this.videos, ...page.items];
                this.page += 1;
                this.hasMore = page.hasMore;

                await this.loadVideoDetails(page.items);
            } catch {
                useNotification().createNotificationError({
                    message: this.$t('sw-media.captions.notificationLoadError'),
                });
            } finally {
                this.isLoadingMore = false;
            }
        },

        async loadVideoDetails(videos: Entity<'media'>[]): Promise<void> {
            const [folderPaths, coverUrls] = await Promise.all([
                loadFolderPaths(
                    videos.map((video) => video.mediaFolderId),
                    this.$t('sw-media.index.rootFolderName'),
                ),
                this.loadCoverUrls(videos),
            ]);

            this.folderPaths = new Map([...this.folderPaths, ...folderPaths]);
            this.coverUrls = { ...this.coverUrls, ...coverUrls };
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

            void this.loadVideos();
        },

        /** Picking a video fills the language from the file name, if that video does not have it yet */
        selectVideo(video: Entity<'media'>): void {
            this.selectedVideo = video;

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
                    { mediaId: captionMediaId, language, label: null, default: false },
                ]);

                useNotification().createNotificationSuccess({
                    message: this.$t('sw-media.captions.notificationLinked', {
                        language: getLanguageName(language, this.locale),
                        video: this.fullName(video),
                    }),
                });

                this.$emit('caption-linked', captionMediaId);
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
