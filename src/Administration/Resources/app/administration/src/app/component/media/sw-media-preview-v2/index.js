import {
    getFileIconFormat,
    getFileIconSize,
    getFileNameOfUrl,
    getMimeTypeByFileName,
    isPlayableMediaFormat,
    shouldShowUnsupportedFormatWarning,
} from 'src/app/service/media-format.service';
import { getVideoCaptions, loadCaptionTracks, releaseCaptionTracks } from 'src/app/service/video-caption.service';
import useNotification from 'src/app/composables/use-notification';
import template from './sw-media-preview-v2.html.twig';
import './sw-media-preview-v2.scss';

const { Context, Filter } = Shopware;
const { fileReader, EventBus } = Shopware.Utils;

/**
 * @status ready
 * @description The <u>sw-media-preview-v2</u> component is used to show a preview of media objects.
 * @sw-package discovery
 * @example-type code-only
 * @component-example
 * <sw-media-preview-v2
 *      :source="item.id"
 *      :show-controls="true"
 *      :autoplay="false"
 *      :use-thumbnails="false">
 * </sw-media-preview-v2>
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: {
        repositoryFactory: { from: 'repositoryFactory' },
        feature: { from: 'feature' },
        // Only the file icon needs it, so a parent that does not provide it still renders the preview.
        fileValidationService: {
            from: 'fileValidationService',
            default: () => Shopware.Service('fileValidationService'),
        },
    },

    emits: ['click', 'media-preview-play', 'media-preview-load-error'],

    /**
     * @deprecated tag:v6.8.0 - Will be removed without replacement. The preview renders `mt-file-icon` instead of the placeholder images.
     */
    placeholderThumbnailsBasePath: '/administration/administration/static/img/media-preview/',

    /**
     * @deprecated tag:v6.8.0 - Will be removed without replacement. `mt-file-icon` derives the icon from the file name and mime type.
     */
    placeHolderThumbnails: {
        application: {
            'adobe.illustrator': 'icons-multicolor-file-thumbnail-ai',
            illustrator: 'icons-multicolor-file-thumbnail-ai',
            postscript: 'icons-multicolor-file-thumbnail-ai',
            msword: 'icons-multicolor-file-thumbnail-doc',
            'vnd.openxmlformats-officedocument.wordprocessingml.document': 'icons-multicolor-file-thumbnail-doc',
            pdf: 'icons-multicolor-file-thumbnail-pdf',
            'vnd.ms-excel': 'icons-multicolor-file-thumbnail-xls',
            'vnd.openxmlformats-officedocument.spreadsheetml.sheet': 'icons-multicolor-file-thumbnail-xls',
            'vnd.ms-powerpoint': 'icons-multicolor-file-thumbnail-ppt',
            'vnd.openxmlformats-officedocument.presentationml.presentation': 'icons-multicolor-file-thumbnail-ppt',
            glb: 'icons-multicolor-file-thumbnail-glb',
            'octet-stream': 'icons-multicolor-file-thumbnail-glb',
        },
        video: {
            'x-msvideo': 'icons-multicolor-file-thumbnail-avi',
            quicktime: 'icons-multicolor-file-thumbnail-mov',
            mp4: 'icons-multicolor-file-thumbnail-mp4',
        },
        text: {
            csv: 'icons-multicolor-file-thumbnail-csv',
            plain: 'icons-multicolor-file-thumbnail-txt',
        },
        image: {
            gif: 'icons-multicolor-file-thumbnail-gif',
            jpeg: 'icons-multicolor-file-thumbnail-jpg',
            'svg+xml': 'icons-multicolor-file-thumbnail-svg',
        },
        model: {
            'gltf-binary': 'icons-multicolor-file-thumbnail-glb',
        },
    },

    props: {
        source: {
            required: true,
        },

        showControls: {
            type: Boolean,
            required: false,
            default: false,
        },

        autoplay: {
            type: Boolean,
            required: false,
            default: false,
        },

        transparency: {
            type: Boolean,
            required: false,
            default: true,
        },

        useThumbnails: {
            type: Boolean,
            required: false,
            default: true,
        },

        hideTooltip: {
            type: Boolean,
            required: false,
            default: true,
        },

        mediaIsPrivate: {
            type: Boolean,
            required: false,
            default: false,
        },

        /**
         * Hides the play button of a video or audio preview, for places that show the preview but cannot play it.
         * @private
         */
        hidePlayButton: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    data() {
        return {
            trueSource: null,
            width: 0,
            height: 0,
            dataUrl: '',
            urlPreviewFailed: false,
            imagePreviewFailed: false,
            videoPreviewFailed: false,
            captionTracks: [],
        };
    },

    computed: {
        mediaRepository() {
            return this.repositoryFactory.create('media');
        },

        mediaPreviewClasses() {
            return {
                'is--icon': this.isIcon,
                'is--no-media': !this.source,
            };
        },

        transparencyClass() {
            return {
                'shows--transparency': this.canBeTransparent,
            };
        },

        canBeTransparent() {
            if (!this.transparency) {
                return false;
            }

            return this.isIcon || this.mimeTypeGroup === 'image';
        },

        mimeType() {
            if (!this.trueSource) {
                return '';
            }

            if (this.trueSource instanceof File) {
                return this.trueSource.type;
            }

            if (this.trueSource instanceof URL) {
                return 'application/octet-stream';
            }

            return this.trueSource.mimeType;
        },

        mimeTypeGroup() {
            if (!this.mimeType) {
                return '';
            }

            return this.mimeType.split('/')[0];
        },

        isPlayable() {
            return isPlayableMediaFormat(this.mimeType);
        },

        showUnsupportedFormatWarning() {
            return shouldShowUnsupportedFormatWarning(this.mimeType);
        },

        isIcon() {
            return /.*svg.*/.test(this.mimeType);
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement. The preview renders `mt-file-icon` instead of the placeholder images.
         */
        // eslint-disable-next-line sw-deprecation-rules/require-deprecation-guard -- the placeholder images without the v6.8.0.0 flag read it on every render
        placeholderIcon() {
            if (!this.mimeType) {
                return 'icons-multicolor-file-thumbnail-broken';
            }

            const mediaTypeIconGroup = this.$options.placeHolderThumbnails[this.mimeTypeGroup];
            if (mediaTypeIconGroup) {
                const mediaTypeIcon = mediaTypeIconGroup[`${this.mimeType.split('/')[1]}`];
                if (mediaTypeIcon) {
                    return mediaTypeIcon;
                }
            }

            return 'icons-multicolor-file-thumbnail-normal';
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement. The preview renders `mt-file-icon` instead of the placeholder images.
         */
        // eslint-disable-next-line sw-deprecation-rules/require-deprecation-guard -- the placeholder images without the v6.8.0.0 flag read it on every render
        placeholderIconPath() {
            return `${this.$options.placeholderThumbnailsBasePath}${this.placeholderIcon}.svg`;
        },

        /**
         * Name of the file behind the preview, with its extension. A media entity keeps name and extension apart,
         * a browser `File` has only the full name, and a URL carries it in its path.
         */
        fileIconName() {
            const source = this.trueSource;

            if (!source || typeof source !== 'object') {
                return '';
            }

            if (source instanceof URL) {
                return getFileNameOfUrl(source);
            }

            if (source.fileName) {
                return this.mediaNameFilter(source, source.fileName);
            }

            return source.name ?? '';
        },

        /**
         * Mime type the file icon is derived from. The type of a URL is taken from its file extension, as the browser
         * cannot read it.
         */
        fileIconMimeType() {
            if (!this.isUrl) {
                return this.mimeType;
            }

            return getMimeTypeByFileName(this.fileIconName, this.fileValidationService);
        },

        /**
         * Format of the file icon, from the mime type the server detected for a stored media entity. A picked file
         * and a URL have no such mime type, so the icon derives their format from the file name.
         */
        fileIconFormat() {
            return getFileIconFormat(this.trueSource?.mimeType, this.fileValidationService);
        },

        /**
         * Accessible name of the file icon. The broken icon only shows a cross, so its name says what happened.
         */
        fileIconLabel() {
            if (this.fileIconBroken) {
                return this.$t('sw-media.sidebar.infoMissingFile.titleMissingFile');
            }

            return this.fileIconName || this.fileIconMimeType;
        },

        /**
         * The file cannot be shown: the browser could not load the image or video, or the media has no file.
         */
        fileIconBroken() {
            return this.imagePreviewFailed || this.videoPreviewFailed || (!this.mimeType && !this.fileIconName);
        },

        /**
         * A private video cannot be streamed, and one the browser could not load has nothing to show. Both show the
         * file icon instead of the video. Without the major flag a failed video keeps its element, as before.
         */
        showVideoFallback() {
            return this.mediaIsPrivate || (this.videoPreviewFailed && this.feature.isActive('v6.8.0.0'));
        },

        /**
         * Without controls the preview cannot play, the button only emits `media-preview-play`. No place in the
         * Administration plays the file on it, so the button is gone with the next major.
         */
        showPlayButton() {
            return !this.showControls && !this.hidePlayButton && !this.feature.isActive('v6.8.0.0');
        },

        /**
         * Size of the file icon for the size of the preview. An audio file shares the preview with its player.
         */
        fileIconSize() {
            const share = this.isPlayable && this.mimeTypeGroup === 'audio' ? 0.5 : 0.6;

            return getFileIconSize(this.width, this.height, share);
        },

        lockIsVisible() {
            return this.width > 40;
        },

        aiOriginIsVisible() {
            return !!this.trueSource?.aiOrigin && this.width >= 100;
        },

        aiOriginIsCompact() {
            return this.width < 180;
        },

        previewUrl() {
            if (!this.trueSource) {
                return '';
            }

            if (this.isFile) {
                if (this.mimeTypeGroup === 'video') {
                    return this.getObjectUrlFromFile();
                }

                this.getDataUrlFromFile();
                return this.dataUrl;
            }

            if (this.isUrl) {
                return this.trueSource.href;
            }

            if (this.isRelativePath) {
                return this.trueSource;
            }

            return this.trueSource.url;
        },

        isUrl() {
            return this.trueSource instanceof URL;
        },

        isFile() {
            return this.trueSource instanceof File;
        },

        isRelativePath() {
            return typeof this.trueSource === 'string';
        },

        alt() {
            if (this.trueSource.alt) {
                return this.trueSource.alt;
            }
            return this.trueSource.fileName;
        },

        mediaName() {
            if (!this.trueSource) {
                return this.$t('global.sw-media-preview-v2.textNoMedia');
            }

            return this.mediaNameFilter(this.trueSource, this.trueSource.fileName);
        },

        mediaNameFilter() {
            return Filter.getByName('mediaName');
        },

        assetFilter() {
            return Filter.getByName('asset');
        },

        sourceSet() {
            if (this.isFile || this.isUrl || !this.trueSource) {
                return '';
            }

            return this.buildSourceSet(this.trueSource);
        },

        videoCoverMedia() {
            if (!this.trueSource || typeof this.trueSource !== 'object') {
                return null;
            }

            return this.trueSource.extensions?.videoCoverMedia ?? null;
        },

        videoCoverPoster() {
            return this.videoCoverMedia?.url ?? null;
        },

        hasVideoCover() {
            return Boolean(this.videoCoverPoster) && !this.mediaIsPrivate;
        },

        videoPreloadValue() {
            return this.hasVideoCover ? 'none' : 'metadata';
        },

        // Captions are only offered where the player has controls to switch them
        videoCaptions() {
            if (!this.showControls || this.mediaIsPrivate || !this.trueSource || typeof this.trueSource !== 'object') {
                return [];
            }

            return getVideoCaptions(this.trueSource);
        },

        videoCaptionsKey() {
            return JSON.stringify(this.videoCaptions);
        },
    },

    watch: {
        source() {
            this.urlPreviewFailed = false;
            this.imagePreviewFailed = false;
            this.videoPreviewFailed = false;
            this.fetchSourceIfNecessary();
        },
        previewUrl(newUrl, oldUrl) {
            if (!newUrl || newUrl === oldUrl) {
                return;
            }

            this.reloadMediaElement();
        },
        videoCaptionsKey() {
            this.loadCaptionTracks();
        },
    },

    created() {
        this.createdComponent();
    },

    beforeUnmount() {
        this.beforeUnmountedComponent();
    },

    mounted() {
        this.mountedComponent();
    },

    methods: {
        createdComponent() {
            // Not reactive on purpose: the object URL is created while the preview URL is computed.
            this.objectUrlFile = null;
            this.objectUrl = '';

            this.fetchSourceIfNecessary();
            EventBus.on('sw-media-library-item-updated', this.onMediaLibraryItemUpdated);
        },

        beforeUnmountedComponent() {
            EventBus.off('sw-media-library-item-updated', this.onMediaLibraryItemUpdated);
            this.releaseCaptionTracks();
            this.releaseObjectUrl();
            this.resizeObserver?.disconnect();
        },

        releaseCaptionTracks() {
            releaseCaptionTracks(this.captionTracks);
            this.captionTracks = [];
        },

        async loadCaptionTracks() {
            const captions = this.videoCaptions;
            const captionsKey = this.videoCaptionsKey;
            const locale = Shopware.Store.get('session').currentLocale ?? 'en-GB';

            this.releaseCaptionTracks();

            if (captions.length === 0) {
                return;
            }

            const { tracks, hasFailures } = await loadCaptionTracks(captions, locale);

            if (hasFailures) {
                useNotification().createNotificationError({
                    message: this.$t('global.sw-media-preview-v2.captionsLoadError'),
                });
            }

            // The video or its captions changed while the files were loading
            if (captionsKey !== this.videoCaptionsKey) {
                releaseCaptionTracks(tracks);

                return;
            }

            this.captionTracks = tracks;
        },

        mountedComponent() {
            this.updateSize();

            // The file icon follows the size of the preview, e.g. when the presentation of the media grid changes.
            this.resizeObserver = window.ResizeObserver ? new ResizeObserver(this.updateSize) : null;
            this.resizeObserver?.observe(this.$el);
            this.resizeObserver?.observe(this.$el.offsetParent ?? this.$el);
        },

        /**
         * The preview itself has no height unless a parent gives it one, as its content is positioned in the next
         * positioned parent. The height is then the one of that box.
         */
        updateSize() {
            const parent = this.$el.offsetParent ?? this.$el.parentElement;

            this.width = this.$el.offsetWidth;
            this.height = (this.$el.offsetHeight > 0 || !parent ? this.$el : parent).clientHeight;
        },

        async fetchSourceIfNecessary() {
            if (!this.source) {
                return;
            }

            if (typeof this.source !== 'string') {
                this.trueSource = this.source[0] ?? this.source;
                await this.ensureVideoCoverMedia();

                return;
            }

            try {
                this.trueSource = await this.mediaRepository.get(this.source, Context.api);
                await this.ensureVideoCoverMedia();
            } catch {
                this.trueSource = this.source;
            }
        },

        onPlayClick(originalDomEvent) {
            if (!(originalDomEvent.shiftKey || originalDomEvent.ctrlKey)) {
                originalDomEvent.stopPropagation();
                this.$emit('media-preview-play', {
                    originalDomEvent,
                    item: this.trueSource,
                });
            }
        },

        async getDataUrlFromFile() {
            if (this.mimeTypeGroup !== 'image') {
                return;
            }

            this.dataUrl = await fileReader.readAsDataURL(this.trueSource);
        },

        /**
         * A video file is too large to read as a data URL, the browser plays it from an object URL instead.
         * The URL is kept for the file it was created for, as each call would create a new one.
         * @private
         */
        getObjectUrlFromFile() {
            if (this.objectUrlFile !== this.trueSource) {
                this.releaseObjectUrl();
                this.objectUrlFile = this.trueSource;
                this.objectUrl = URL.createObjectURL(this.trueSource);
            }

            return this.objectUrl;
        },

        /** @private */
        releaseObjectUrl() {
            if (this.objectUrl) {
                URL.revokeObjectURL(this.objectUrl);
            }

            this.objectUrlFile = null;
            this.objectUrl = '';
        },

        /**
         * The browser could not load the video, e.g. as the file is broken or its codec is not supported.
         * A `<source>` reports a file it cannot fetch or play, the `<video>` one it fails to decode.
         * @private
         */
        onMediaLoadError() {
            this.videoPreviewFailed = true;
            this.$emit('media-preview-load-error', { item: this.trueSource });
        },

        reloadMediaElement() {
            if (!this.isPlayable || (this.mimeTypeGroup !== 'video' && this.mimeTypeGroup !== 'audio')) {
                return;
            }

            this.$nextTick(() => {
                const element = this.$refs.mediaElement;

                if (typeof element?.load === 'function') {
                    element.load();
                }
            });
        },

        removeUrlPreview() {
            this.urlPreviewFailed = true;
        },

        showEvent() {
            if (!this.isFile) {
                this.imagePreviewFailed = true;
            }
        },

        onMediaLibraryItemUpdated(mediaId) {
            const currentMediaId = this.getCurrentMediaId();

            if (!currentMediaId || currentMediaId !== mediaId) {
                return;
            }

            this.fetchSourceIfNecessary();
        },

        getCurrentMediaId() {
            if (typeof this.source === 'string') {
                return this.source;
            }

            const entity = Array.isArray(this.source) ? this.source[0] : this.source;
            return entity?.id ?? this.trueSource?.id ?? null;
        },

        async ensureVideoCoverMedia() {
            if (!this.trueSource || typeof this.trueSource !== 'object') {
                return;
            }

            const coverMediaId = this.getVideoCoverMediaId(this.trueSource);

            if (!coverMediaId) {
                return;
            }

            const existingCover = this.trueSource.extensions?.videoCoverMedia;
            if (existingCover && existingCover.id === coverMediaId) {
                return;
            }

            try {
                const coverMedia = await this.mediaRepository.get(coverMediaId, Context.api);

                this.trueSource.extensions = {
                    ...(this.trueSource.extensions ?? {}),
                    videoCoverMedia: coverMedia,
                };
            } catch {
                // ignore fetch errors for cover preview
            }
        },

        getVideoCoverMediaId(mediaEntity) {
            const coverMediaId = mediaEntity?.metaData?.video?.coverMediaId;

            return typeof coverMediaId === 'string' ? coverMediaId : null;
        },

        buildSourceSet(media) {
            if (!media || media instanceof File || media instanceof URL || typeof media === 'string') {
                return '';
            }

            const thumbnails = Array.isArray(media.thumbnails) ? media.thumbnails : [];

            if (thumbnails.length === 0) {
                return '';
            }

            const sources = thumbnails.map((thumbnail) => {
                const url = this.feature.isActive('v6.8.0.0') ? thumbnail.url : encodeURI(thumbnail.url);

                return `${url} ${thumbnail.width}w`;
            });

            return sources.join(', ');
        },
    },
};
