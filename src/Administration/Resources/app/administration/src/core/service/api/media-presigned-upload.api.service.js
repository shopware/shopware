/**
 * @sw-package discovery
 */
import Axios from 'axios';
import detectAiOrigin from 'src/core/helper/ai-origin.helper';
import { fileReader } from 'src/core/service/util.service';
import { UploadEvents } from './media.api.service';
import ApiService from '../api.service';

const s3Client = Axios.create();

/**
 * Text-based MIME types that must be served with an explicit `charset=utf-8`, otherwise browsers render
 * multi-byte characters (ä, ö, ü, ß, …) as mojibake when the object is served directly from S3/CDN.
 *
 * IMPORTANT: This is the client-side mirror of `FileInfoHelper::TEXT_BASED_MIME_TYPES` in
 * src/Core/Content/Media/File/FileInfoHelper.php. In the presigned direct-to-S3 flow the `Content-Type` header
 * sent on the PUT must match the value the server presigned byte-for-byte, or S3 rejects the upload with
 * `SignatureDoesNotMatch`. Keep both lists in sync.
 */
const TEXT_BASED_MIME_TYPES = [
    'text/plain',
    'text/csv',
    'text/html',
    'text/xml',
    'application/json',
    'application/xml',
];

/**
 * Mirror of `FileInfoHelper::addCharset()` (PHP). Must produce the identical string for the presign signature.
 *
 * @param {string} mimeType
 * @returns {string}
 */
function withCharset(mimeType) {
    return TEXT_BASED_MIME_TYPES.includes(mimeType) ? `${mimeType}; charset=utf-8` : mimeType;
}

/**
 * @class
 * @extends ApiService
 */
class MediaPresignedUploadApiService extends ApiService {
    constructor(httpClient, loginService, apiEndpoint = 'media') {
        super(httpClient, loginService, apiEndpoint);
        this.name = 'mediaPresignedUploadService';
    }

    /**
     * @returns {Promise<{mediaId: EntityKey<'media'>, url: string, path: string, expiresAt: string, isDuplicate: boolean}>}
     */
    prepareUpload({
        fileName,
        extension,
        mimeType,
        mediaFolderId = null,
        isPrivate = false,
        mediaId = null,
        fileSize = null,
    }) {
        return this.httpClient
            .post(
                '/_action/media/presign-upload',
                JSON.stringify({
                    fileName,
                    extension,
                    mimeType,
                    mediaFolderId,
                    private: isPrivate,
                    mediaId,
                    fileSize,
                }),
                {
                    headers: this.getBasicHeaders(),
                },
            )
            .then((response) => {
                return ApiService.handleResponse(response);
            });
    }

    /**
     * @returns {Promise<void>}
     */
    uploadToPresignedUrl(presignedUrl, file, mimeType, onProgress = null) {
        return s3Client.put(presignedUrl, file, {
            // Must match the ContentType the server presigned byte-for-byte (see withCharset above).
            headers: { 'Content-Type': withCharset(mimeType) },
            onUploadProgress: onProgress
                ? (progressEvent) => {
                      onProgress({
                          loaded: progressEvent.loaded,
                          total: progressEvent.total ?? file.size,
                      });
                  }
                : undefined,
            timeout: 0,
        });
    }

    /**
     * @returns {Promise<{mediaId: EntityKey<'media'>}>}
     */
    finalizeUpload(mediaId, { fileName, extension, mimeType, path, width = null, height = null, aiOrigin = null }) {
        const body = { fileName, extension, mimeType, path, ...(aiOrigin ? { aiOrigin } : {}) };

        if (width !== null && height !== null) {
            body.width = width;
            body.height = height;
        }

        return this.httpClient
            .post(`/_action/media/${mediaId}/finalize-upload`, JSON.stringify(body), {
                headers: this.getBasicHeaders(),
            })
            .then((response) => {
                return ApiService.handleResponse(response);
            });
    }

    /**
     * Resolves image dimensions from a File using the browser's native decoding.
     * Returns null for non-image files.
     *
     * @returns {Promise<{width: number, height: number}|null>}
     */
    getImageDimensions(file) {
        if (!file.type || !file.type.startsWith('image/')) {
            return Promise.resolve(null);
        }

        const svgTypes = ['image/svg+xml'];
        if (svgTypes.includes(file.type)) {
            return Promise.resolve(null);
        }

        return new Promise((resolve) => {
            const url = URL.createObjectURL(file);
            const img = new Image();

            img.onload = () => {
                resolve({ width: img.naturalWidth, height: img.naturalHeight });
                URL.revokeObjectURL(url);
            };

            img.onerror = () => {
                resolve(null);
                URL.revokeObjectURL(url);
            };

            img.src = url;
        });
    }

    /**
     * @returns {Promise<void>}
     */
    runUploads(uploadTag, files, options, { getListeners, createEvent }) {
        const totalFiles = files.length;
        let successCount = 0;
        let failureCount = 0;

        const emit = (action, payload) => {
            getListeners(uploadTag).forEach((listener) => {
                listener(createEvent(action, uploadTag, payload));
            });
        };

        return Promise.all(
            files.map(async (fileHandle) => {
                const { fileName, extension } = fileReader.getNameAndExtensionFromFile(fileHandle);
                const mimeType = fileHandle.type || 'application/octet-stream';
                let mediaId = null;
                let result = null;

                try {
                    const [prepareResult, dimensions, aiOrigin] = await Promise.all([
                        this.prepareUpload({
                            fileName,
                            extension,
                            mimeType,
                            fileSize: fileHandle.size,
                            ...options,
                        }),
                        this.getImageDimensions(fileHandle),
                        detectAiOrigin(fileHandle),
                    ]);

                    result = prepareResult;
                    mediaId = result.mediaId;

                    if (result.isDuplicate) {
                        throw this.buildDuplicateError(fileName, extension);
                    }

                    emit(UploadEvents.UPLOAD_ADDED, {
                        data: [{ targetId: mediaId, src: fileHandle }],
                    });

                    await this.uploadToPresignedUrl(result.url, fileHandle, mimeType, (progress) => {
                        emit(UploadEvents.UPLOAD_PROGRESS, {
                            targetId: mediaId,
                            loaded: progress.loaded,
                            total: progress.total,
                        });
                    });

                    await this.finalizeUpload(mediaId, {
                        fileName,
                        extension,
                        mimeType,
                        path: result.path,
                        width: dimensions?.width ?? null,
                        height: dimensions?.height ?? null,
                        aiOrigin,
                    });

                    successCount += 1;
                    emit(UploadEvents.UPLOAD_FINISHED, {
                        targetId: mediaId,
                        successAmount: successCount,
                        failureAmount: failureCount,
                        totalAmount: totalFiles,
                    });
                } catch (error) {
                    failureCount += 1;
                    emit(UploadEvents.UPLOAD_FAILED, {
                        targetId: mediaId ?? fileHandle.name,
                        fileName,
                        extension,
                        src: fileHandle,
                        isPrivate: options.isPrivate ?? false,
                        uploadTag,
                        error,
                        successAmount: successCount,
                        failureAmount: failureCount,
                        totalAmount: totalFiles,
                    });
                }
            }),
        );
    }

    buildDuplicateError(fileName, extension) {
        return {
            response: {
                data: {
                    errors: [
                        {
                            status: '400',
                            code: 'CONTENT__MEDIA_DUPLICATED_FILE_NAME',
                            detail: `A file with the name "${fileName}.${extension}" already exists.`,
                        },
                    ],
                },
            },
        };
    }
}

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default MediaPresignedUploadApiService;
