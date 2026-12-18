import { startC2pa } from 'src/core/helper/ai-origin.helper';
import { isPlayableMediaFormat, shouldShowUnsupportedFormatWarning } from 'src/app/service/media-format.service';
import template from './sw-media-upload-v2.html.twig';
import './sw-media-upload-v2.scss';

const { Mixin, Context } = Shopware;
const { Criteria } = Shopware.Data;
const { fileReader } = Shopware.Utils;
const { fileSize } = Shopware.Utils.format;
const INPUT_TYPE_FILE_UPLOAD = 'file-upload';
const INPUT_TYPE_URL_UPLOAD = 'url-upload';

/**
 * Mime types the server also detects for more specific formats, e.g. `text/plain` for a CSV file
 * or `application/zip` for an office document. They say less about the file than its extension.
 */
const GENERIC_MIME_TYPES = [
    'application/octet-stream',
    'text/plain',
    'application/zip',
    'application/x-zip',
    'application/x-zip-compressed',
];

function isDuplicationException(error) {
    return error?.response?.data?.errors?.some((err) => {
        return err.code === 'CONTENT__MEDIA_DUPLICATED_FILE_NAME';
    });
}

/**
 * @status ready
 * @description The <u>sw-media-upload-v2</u> component is used wherever an upload is needed. It supports drag & drop-,
 * file- and url-upload and comes in various forms.
 * @sw-package discovery
 * @example-type code-only
 * @component-example
 * <sw-media-upload-v2
 *     upload-tag="my-upload-tag"
 *     variant="regular"
 *     :allow-multi-select="false"
 *     label="My image-upload"
 * ></sw-media-upload-v2>
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: [
        'repositoryFactory',
        'mediaService',
        'mediaPresignedUploadService',
        'feature',
        'fileValidationService',
    ],

    emits: [
        'media-drop',
        'media-upload-sidebar-open',
        'media-upload-remove-image',
        'media-upload-add-file',
    ],

    mixins: [Mixin.getByName('notification')],

    props: {
        source: {
            type: [Object, String, File],
            required: false,
            default: null,
        },

        variant: {
            type: String,
            required: false,
            validValues: ['compact', 'regular', 'small'],
            validator(value) {
                return ['compact', 'regular', 'small'].includes(value);
            },
            default: 'regular',
        },

        uploadTag: {
            type: String,
            required: true,
        },

        allowMultiSelect: {
            type: Boolean,
            required: false,
            default: true,
        },

        addFilesOnMultiselect: {
            type: Boolean,
            required: false,
            default: false,
        },

        label: {
            type: String,
            required: false,
            default: null,
        },

        buttonLabel: {
            type: String,
            required: false,
            default: '',
        },

        defaultFolder: {
            type: String,
            required: false,
            validator(value) {
                return value.length > 0;
            },
            default: null,
        },

        targetFolderId: {
            type: String,
            required: false,
            default: null,
        },

        helpText: {
            type: String,
            required: false,
            default: null,
        },

        sourceContext: {
            type: Object,
            required: false,
            default: null,
        },

        fileAccept: {
            type: String,
            required: false,
            default: '*/*',
        },

        extensionAccept: {
            type: String,
            required: false,
            default: null,
        },

        extensionMimeTypesByExtension: {
            type: Object,
            required: false,
            default: () => ({}),
        },

        maxFileSize: {
            type: Number,
            required: false,
            default: null,
        },

        disabled: {
            type: Boolean,
            required: false,
            default: false,
        },

        privateFilesystem: {
            type: Boolean,
            required: false,
            default: false,
        },

        useFileData: {
            type: Boolean,
            required: false,
            default: false,
        },

        required: {
            type: Boolean,
            required: false,
            default: false,
        },

        onMediaUploadSidebarOpen: {
            type: Function,
            required: false,
            default: null,
        },
    },

    data() {
        return {
            multiSelect: this.allowMultiSelect,
            inputType: INPUT_TYPE_FILE_UPLOAD,
            preview: null,
            // File name of a URL upload, including the extension entered in the URL form.
            // Only applies to the `preview` of that upload, a URL passed as `source` is resolved from the URL itself.
            urlUploadFileName: '',
            // The browser could not load a frame of the selected video, so it falls back to the file icon.
            videoPreviewFailed: false,
            isDragActive: false,
            defaultFolderId: null,
            isUploadUrlFeatureEnabled: Shopware.Store.get('context').app.config?.settings?.enableUrlFeature ?? false,
            isLoading: false,
            // Ids of media entities created via `sync` whose upload has not finished yet.
            pendingUploadMediaIds: new Set(),
        };
    },

    computed: {
        defaultFolderRepository() {
            return this.repositoryFactory.create('media_default_folder');
        },

        mediaRepository() {
            return this.repositoryFactory.create('media', '', {
                keepApiErrors: true,
            });
        },

        showPreview() {
            return !this.multiSelect;
        },

        /**
         * The file shown in the preview box: the selected media entity, or the picked file until it is uploaded.
         */
        previewFile() {
            return this.source || this.preview || null;
        },

        previewFileName() {
            const file = this.previewFile;

            if (file instanceof URL) {
                return this.getFileNameByUrl(file);
            }

            // A media entity keeps name and extension apart, a browser `File` has only the full name.
            if (file?.fileName) {
                return this.mediaNameFilter(file, file.fileName);
            }

            return file?.name ?? '';
        },

        previewMimeType() {
            const file = this.previewFile;

            if (file instanceof URL) {
                // An extension can belong to several mime types, e.g. `mp3` to `video/mp3` and `audio/mpeg`.
                // A playable one wins, so the file is not reported as an unsupported format.
                const mimeTypes = this.fileValidationService.getMimeTypesByFileName(this.previewFileName);

                return mimeTypes.find(isPlayableMediaFormat) ?? mimeTypes[0] ?? '';
            }

            return file?.mimeType ?? file?.type ?? '';
        },

        /**
         * Format of the file icon of a stored media entity, taken from its mime type. The server detects that from
         * the content of the file, so it wins over the extension, which is only part of the name. Without a result
         * the icon derives the format from the file name. A picked file and a URL have no such mime type.
         */
        previewFileFormat() {
            const mimeType = this.previewFile?.mimeType;

            if (!mimeType || GENERIC_MIME_TYPES.includes(mimeType)) {
                return undefined;
            }

            return this.fileValidationService.extensionByType[mimeType]?.[0];
        },

        /**
         * Accessible name of the file icon. A picked file has no separate file name text, so the icon carries it.
         */
        previewFileLabel() {
            return this.previewFileName || this.previewMimeType;
        },

        /**
         * A video is shown like an image, with its cover or first frame. That needs a format the browser plays
         * and a file to load it from: a stored media entity or a picked file, but not a URL.
         */
        hasVideoPreview() {
            const file = this.previewFile;
            const mimeType = this.previewMimeType;

            if (this.videoPreviewFailed || !mimeType.startsWith('video/') || !isPlayableMediaFormat(mimeType)) {
                return false;
            }

            return file instanceof File || !!file?.url;
        },

        /**
         * Files without an image or video preview are shown as a file icon.
         */
        showFileIcon() {
            const file = this.previewFile;

            if (!file || typeof file !== 'object') {
                return false;
            }

            return !this.previewMimeType.startsWith('image/') && !this.hasVideoPreview;
        },

        /**
         * The file icon replaces the preview, which warns about video and audio formats not every browser plays.
         */
        showUnsupportedFormatWarning() {
            return shouldShowUnsupportedFormatWarning(this.previewMimeType);
        },

        hasOpenMediaButtonListener() {
            return !!this.onMediaUploadSidebarOpen;
        },

        isDragActiveClass() {
            return {
                'is--active': this.isDragActive,
                'is--multi': this.variant === 'regular' && !!this.multiSelect,
                'is--small': this.variant === 'small',
            };
        },

        mediaFolderId() {
            return this.defaultFolderId || this.targetFolderId;
        },

        isUrlUpload() {
            return this.inputType === INPUT_TYPE_URL_UPLOAD;
        },

        isFileUpload() {
            return this.inputType === INPUT_TYPE_FILE_UPLOAD;
        },

        uploadUrlFeatureEnabled() {
            return this.isUploadUrlFeatureEnabled;
        },

        swFieldLabelClasses() {
            return {
                'is--required': this.required,
            };
        },

        buttonFileUploadLabel() {
            if (this.buttonLabel === '') {
                return this.$t('global.sw-media-upload-v2.buttonFileUpload');
            }

            return this.buttonLabel;
        },

        mediaNameFilter() {
            return Shopware.Filter.getByName('mediaName');
        },

        presignedUploadSupported() {
            return Shopware.Store.get('context').app.config?.settings?.presignedUploadSupported ?? false;
        },
    },

    watch: {
        async defaultFolder() {
            this.defaultFolderId = await this.getDefaultFolderId();
        },

        disabled(newValue) {
            if (newValue) {
                this.isDragActive = false;
            }
        },

        previewFile() {
            this.videoPreviewFailed = false;
        },
    },

    created() {
        this.createdComponent();
    },

    mounted() {
        this.mountedComponent();
    },

    beforeUnmount() {
        this.beforeDestroyComponent();
    },

    methods: {
        async createdComponent() {
            this.mediaService.addListener(this.uploadTag, this.handleMediaServiceUploadEvent);

            if (this.mediaFolderId) {
                return;
            }

            if (this.defaultFolder) {
                this.isLoading = true;
                this.defaultFolderId = await this.getDefaultFolderId();
                this.isLoading = false;
            }
        },

        mountedComponent() {
            startC2pa();

            if (this.$refs.dropzone) {
                ['dragover', 'drop'].forEach((event) => {
                    window.addEventListener(event, this.stopEventPropagation, false);
                });
                this.$refs.dropzone.addEventListener('drop', this.onDrop);

                window.addEventListener('dragenter', this.onDragEnter);
                window.addEventListener('dragleave', this.onDragLeave);
            }
        },

        beforeDestroyComponent() {
            this.cleanupOrphanedMedia();

            this.mediaService.removeByTag(this.uploadTag);
            this.mediaService.removeListener(this.uploadTag, this.handleMediaServiceUploadEvent);

            ['dragover', 'drop'].forEach((event) => {
                window.removeEventListener(event, this.stopEventPropagation, false);
            });
            if (this.$refs.dropzone) {
                this.$refs.dropzone.removeEventListener('drop', this.onDrop);
            }

            window.removeEventListener('dragenter', this.onDragEnter);
            window.removeEventListener('dragleave', this.onDragLeave);
        },

        /*
         * Drop Handler
         */
        onDrop(event) {
            if (this.disabled) {
                return;
            }

            const newMediaFiles = Array.from(event.dataTransfer.files);
            this.isDragActive = false;

            if (newMediaFiles.length === 0) {
                return;
            }

            this.handleFileCheck(newMediaFiles);
        },

        onDropMedia(dragData) {
            if (this.disabled) {
                return;
            }

            this.$emit('media-drop', dragData.mediaItem);
        },

        onDragEnter() {
            if (this.disabled) {
                return;
            }

            this.isDragActive = true;
        },

        onDragLeave(event) {
            if (event.screenX === 0 && event.screenY === 0) {
                this.isDragActive = false;
                return;
            }

            const target = event.target;

            if (target.closest('.sw-media-upload-v2__dropzone')) {
                return;
            }

            this.isDragActive = false;
        },

        stopEventPropagation(event) {
            event.preventDefault();
            event.stopPropagation();
        },

        /*
         * Click handler
         */
        onClickUpload() {
            this.$refs.fileInput.click();
        },

        useUrlUpload() {
            this.inputType = INPUT_TYPE_URL_UPLOAD;
        },

        useFileUpload() {
            this.inputType = INPUT_TYPE_FILE_UPLOAD;
        },

        onClickOpenMediaSidebar() {
            this.$emit('media-upload-sidebar-open');
        },

        /**
         * Resolves the file name of a URL. The name stored by a URL upload wins for the preview of that upload,
         * as it may carry an extension the URL itself does not have.
         */
        getFileNameByUrl(url) {
            if (url === this.preview) {
                return this.urlUploadFileName;
            }

            try {
                const path = new URL(url.href);
                path.search = '';
                path.hash = '';

                const { fileName, extension } = fileReader.getNameAndExtensionFromUrl(path);

                return this.mediaNameFilter({ fileName, fileExtension: extension }, fileName);
            } catch (_error) {
                return '';
            }
        },

        onRemoveMediaItem() {
            if (this.disabled) {
                return;
            }

            this.preview = null;
            this.urlUploadFileName = '';
            this.$emit('media-upload-remove-image');
        },

        /*
         * entry points
         */
        async onUrlUpload({ url, fileExtension }) {
            if (!this.multiSelect) {
                this.mediaService.removeByTag(this.uploadTag);
                this.preview = url;
            }

            let fileInfo;

            try {
                fileInfo = fileReader.getNameAndExtensionFromUrl(url);
            } catch (_error) {
                this.createNotificationError({
                    title: this.$t('global.default.error'),
                    message: this.$t('global.sw-media-upload-v2.notification.invalidUrl.message'),
                });

                return;
            }

            if (fileExtension) {
                fileInfo.extension = fileExtension;
            }

            this.urlUploadFileName = this.mediaNameFilter(
                { fileName: fileInfo.fileName, fileExtension: fileInfo.extension },
                fileInfo.fileName,
            );

            const targetEntity = this.getMediaEntityForUpload();

            await this.mediaRepository.save(targetEntity, Context.api);
            this.mediaService.addUpload(this.uploadTag, {
                src: url,
                targetId: targetEntity.id,
                isPrivate: targetEntity.private,
                ...fileInfo,
            });

            this.useFileUpload();
        },

        onFileInputChange() {
            const newMediaFiles = Array.from(this.$refs.fileInput.files);

            if (!newMediaFiles.length) {
                return;
            }

            this.handleFileCheck(newMediaFiles);

            this.$refs.fileForm.reset();
        },

        /*
         * Helper functions
         */
        async handleUpload(newMediaFiles) {
            if (!this.multiSelect) {
                this.mediaService.removeByTag(this.uploadTag);
                newMediaFiles = [newMediaFiles.pop()];
                this.preview = newMediaFiles[0];
            } else {
                if (!this.preview) {
                    this.preview = [];
                }

                if (this.addFilesOnMultiselect) {
                    this.preview = [...this.preview, ...newMediaFiles];
                } else {
                    this.preview = newMediaFiles;
                }
            }

            if (this.presignedUploadSupported) {
                await this.handlePresignedUpload(newMediaFiles);
                return;
            }
            const syncEntities = [];

            const uploadData = newMediaFiles.map((fileHandle) => {
                const { fileName, extension } = fileReader.getNameAndExtensionFromFile(fileHandle);
                const targetEntity = this.getMediaEntityForUpload();
                syncEntities.push(targetEntity);

                return {
                    src: fileHandle,
                    targetId: targetEntity.id,
                    fileName,
                    extension,
                    isPrivate: targetEntity.private,
                };
            });

            await this.mediaRepository.sync(syncEntities, Context.api);

            syncEntities.forEach((entity) => {
                if (entity.id) {
                    this.pendingUploadMediaIds.add(entity.id);
                }
            });

            await this.mediaService.addUploads(this.uploadTag, uploadData);
        },

        async handlePresignedUpload(files) {
            await this.mediaPresignedUploadService.runUploads(
                this.uploadTag,
                files,
                { mediaFolderId: this.mediaFolderId, isPrivate: this.privateFilesystem },
                {
                    getListeners: (tag) => this.mediaService.getListenerForTag(tag),
                    createEvent: (action, tag, payload) => this.mediaService._createUploadEvent(action, tag, payload),
                },
            );
        },

        getMediaEntityForUpload() {
            const mediaItem = this.mediaRepository.create();
            mediaItem.mediaFolderId = this.mediaFolderId;
            mediaItem.private = this.privateFilesystem;

            return mediaItem;
        },

        /**
         * @internal
         */
        cleanupOrphanedMedia() {
            if (this.pendingUploadMediaIds.size === 0) {
                return;
            }

            const pendingIds = Array.from(this.pendingUploadMediaIds);
            this.pendingUploadMediaIds.clear();

            const criteria = new Criteria(1, pendingIds.length);
            criteria.setIds(pendingIds);

            Promise.resolve()
                .then(() => this.mediaRepository.search(criteria, Context.api))
                .then((mediaItems) => {
                    const orphanedIds = Array.from(mediaItems)
                        .filter((media) => !media.hasFile)
                        .map((media) => media.id);

                    if (orphanedIds.length === 0) {
                        return null;
                    }

                    return this.mediaRepository.syncDeleted(orphanedIds, Context.api);
                })
                .catch((error) => {
                    Shopware.Utils.debug.warn('sw-media-upload-v2', 'Failed to clean up orphaned media', pendingIds, error);
                });
        },

        async getDefaultFolderId() {
            return this.mediaService.getDefaultFolderId(this.defaultFolder);
        },

        handleMediaServiceUploadEvent({ action, payload }) {
            // Keep the id on failure so the orphaned entity is still cleaned up on teardown,
            // except for duplicates, which sw-duplicated-media-v2 still needs and cleans up itself.
            if (action === 'media-upload-finish') {
                this.pendingUploadMediaIds.delete(payload.targetId);
            }

            if (action === 'media-upload-fail') {
                if (isDuplicationException(payload.error)) {
                    this.pendingUploadMediaIds.delete(payload.targetId);
                }

                this.onRemoveMediaItem();
            }
        },

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement. Upload failure notifications are now handled by `sw-upload-status`.
         */
        getUploadFailureMessage(task) {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-media-upload-v2.getUploadFailureMessage() is deprecated. Will be removed without replacement. Upload failure notifications are now handled by `sw-upload-status`.',
            );

            const detail = task?.error?.response?.data?.errors?.[0]?.detail;

            if (typeof detail === 'string' && detail.length > 0) {
                return detail;
            }

            return this.$t('global.sw-media-upload-v2.notification.failure.message');
        },

        checkFileSize(file) {
            if (this.maxFileSize === null || file.size <= this.maxFileSize || file.fileSize <= this.maxFileSize) {
                return true;
            }

            this.createNotificationError({
                message: this.$t(
                    'global.sw-media-upload-v2.notification.invalidFileSize.message',
                    {
                        name: file.name || file.fileName,
                        limit: fileSize(this.maxFileSize),
                    },
                    0,
                ),
            });
            return false;
        },

        checkFileType(file) {
            // Set file type and file name if file is a media entity item
            if (!file?.type && file.id) {
                file.type = file.mimeType;
            }

            if (!file?.name && file.id) {
                file.name = file.fileName;
            }

            const isValidFile = () => {
                if (this.extensionAccept) {
                    return this.fileValidationService.checkByExtension(
                        file,
                        this.extensionAccept,
                        null,
                        this.extensionMimeTypesByExtension,
                    );
                }

                if (this.fileAccept) {
                    return this.fileValidationService.checkByType(file, this.fileAccept);
                }

                return false;
            };

            if (isValidFile()) {
                return true;
            }

            this.createNotificationError({
                message: this.$t(
                    'global.sw-media-upload-v2.notification.invalidFileType.message',
                    {
                        name: file.name,
                        supportedTypes: this.extensionAccept || this.fileAccept,
                    },
                    0,
                ),
            });

            return false;
        },

        handleFileCheck(files) {
            const checkedFiles = files.filter((file) => {
                return this.checkFileSize(file) && this.checkFileType(file);
            });

            if (this.useFileData) {
                this.preview = !this.multiSelect ? checkedFiles[0] : null;
                this.$emit('media-upload-add-file', checkedFiles);
            } else {
                this.handleUpload(checkedFiles);
            }
        },
    },
};
