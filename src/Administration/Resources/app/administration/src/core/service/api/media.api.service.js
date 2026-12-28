/**
 * @sw-package discovery
 */
import { fileReader, array } from 'src/core/service/util.service';
import UploadTask from 'src/core/helper/upload-task.helper';
import detectAiOrigin from 'src/core/helper/ai-origin.helper';
import ApiService from '../api.service';

const UploadEvents = {
    UPLOAD_ADDED: 'media-upload-add',
    UPLOAD_PROGRESS: 'media-upload-progress',
    UPLOAD_FINISHED: 'media-upload-finish',
    UPLOAD_FAILED: 'media-upload-fail',
    UPLOAD_CANCELED: 'media-upload-cancel',
};

/**
 * Gateway for the API end point "media"
 * @class
 * @extends ApiService
 */
class MediaApiService extends ApiService {
    constructor(httpClient, loginService, apiEndpoint = 'media') {
        super(httpClient, loginService, apiEndpoint);
        this.name = 'mediaService';
        this.uploads = [];
        this.$listeners = {};
        this.maxConcurrentUploads = 5;
    }

    hasListeners(uploadTag) {
        if (!uploadTag) {
            return false;
        }

        return this.$listeners.hasOwnProperty(uploadTag);
    }

    hasDefaultListeners() {
        return this.hasListeners('default');
    }

    addListener(uploadTag, callback) {
        if (!this.hasListeners(uploadTag)) {
            this.$listeners[uploadTag] = [];
        }
        this.$listeners[uploadTag].push(callback);
    }

    removeListener(uploadTag, callback) {
        if (!this.hasListeners(uploadTag)) {
            return;
        }

        if (callback === undefined) {
            array.remove(this.$listeners[uploadTag], () => true);
            return;
        }

        array.remove(this.$listeners[uploadTag], (listener) => {
            return listener === callback;
        });
    }

    removeDefaultListener(callback) {
        this.removeListener('default', callback);
    }

    addDefaultListener(callback) {
        // Remove listener is inside "removeDefaultListener" method
        // eslint-disable-next-line listeners/no-missing-remove-event-listener
        this.addListener('default', callback);
    }

    getListenerForTag(uploadTag) {
        const tagListener = this.hasListeners(uploadTag) ? this.$listeners[uploadTag] : [];
        const defaultListeners = this.hasDefaultListeners() ? this.$listeners.default : [];

        return [...tagListener, ...defaultListeners];
    }

    _createUploadEvent(action, uploadTag, payload) {
        return { action, uploadTag, payload };
    }

    addUpload(uploadTag, uploadData) {
        this.addUploads(uploadTag, [uploadData]);
    }

    addUploads(uploadTag, uploadCollection) {
        const tasks = uploadCollection.map((uploadData) => {
            return new UploadTask({ uploadTag, ...uploadData });
        });

        this.uploads.push(...tasks);

        this.getListenerForTag(uploadTag).forEach((listener) => {
            listener(
                this._createUploadEvent(UploadEvents.UPLOAD_ADDED, uploadTag, {
                    data: tasks,
                }),
            );
        });
    }

    keepFile(uploadTag, uploadData) {
        const task = new UploadTask({ uploadTag, ...uploadData });
        const originalTargetId = uploadData?.originalTargetId ?? null;
        this.getListenerForTag(uploadTag).forEach((listener) => {
            listener(
                this._createUploadEvent(UploadEvents.UPLOAD_FINISHED, uploadTag, {
                    targetId: task.targetId,
                    originalTargetId,
                    successAmount: 0,
                    failureAmount: 0,
                    totalAmount: 0,
                    customMessage: 'global.sw-media-upload.notification.assigned.message',
                }),
            );
        });
    }

    cancelUpload(uploadTag, uploadData) {
        const tasks = new UploadTask({ uploadTag, ...uploadData });
        this.getListenerForTag(uploadTag).forEach((listener) => {
            listener(this._createUploadEvent(UploadEvents.UPLOAD_CANCELED, uploadTag, { data: tasks }));
        });
    }

    removeByTag(uploadTag) {
        const removedUploads = array.remove(this.uploads, (upload) => {
            return upload.uploadTag === uploadTag;
        });

        removedUploads.forEach((task) => {
            this.getListenerForTag(uploadTag).forEach((listener) => {
                listener(this._createUploadEvent(UploadEvents.UPLOAD_CANCELED, uploadTag, { data: task }));
            });
        });
    }

    runUploads(tag) {
        const affectedUploads = array.remove(this.uploads, (upload) => {
            return upload.uploadTag === tag;
        });
        const affectedListeners = this.getListenerForTag(tag);

        if (affectedUploads.length === 0) {
            return Promise.resolve();
        }

        const totalUploads = affectedUploads.length;
        let successUploads = 0;
        let failureUploads = 0;

        const iterator = affectedUploads[Symbol.iterator]();

        const runWorker = () => {
            const { value: task, done } = iterator.next();

            if (done) {
                return Promise.resolve();
            }

            if (task.running) {
                return runWorker();
            }

            task.running = true;
            affectedListeners.forEach((listener) => {
                listener(
                    this._createUploadEvent(UploadEvents.UPLOAD_PROGRESS, tag, {
                        targetId: task.targetId,
                        loaded: 0,
                        total: task.src?.size ?? 0,
                    }),
                );
            });

            return this._startUpload(task, tag)
                .then(() => {
                    task.running = false;
                    successUploads += 1;
                    affectedListeners.forEach((listener) => {
                        listener(
                            this._createUploadEvent(UploadEvents.UPLOAD_FINISHED, tag, {
                                targetId: task.targetId,
                                successAmount: successUploads,
                                failureAmount: failureUploads,
                                totalAmount: totalUploads,
                            }),
                        );
                    });
                })
                .catch((cause) => {
                    task.error = cause;
                    task.running = false;
                    failureUploads += 1;
                    task.successAmount = successUploads;
                    task.failureAmount = failureUploads;
                    task.totalAmount = totalUploads;
                    affectedListeners.forEach((listener) => {
                        listener(this._createUploadEvent(UploadEvents.UPLOAD_FAILED, tag, task));
                    });
                })
                .then(() => runWorker());
        };

        const workerCount = Math.min(this.maxConcurrentUploads, affectedUploads.length);
        const workers = Array.from({ length: workerCount }, () => runWorker());

        return Promise.all(workers);
    }

    _startUpload(task, uploadTag = null) {
        if (task.src instanceof File) {
            return Promise.all([fileReader.readAsArrayBuffer(task.src), detectAiOrigin(task.src)]).then(
                ([buffer, aiOrigin]) => {
                    return this.uploadMediaById(
                        task.targetId,
                        task.src.type,
                        buffer,
                        task.extension,
                        task.fileName,
                        uploadTag,
                        aiOrigin,
                    );
                },
            );
        }

        if (task.src instanceof URL) {
            return this.uploadMediaFromUrl(task.targetId, task.src.href, task.extension, task.fileName);
        }

        return Promise.reject(new Error('src of upload must either be an instance of File or URL'));
    }

    uploadMediaById(id, mimeType, data, extension, fileName = id, uploadTag = null, aiOrigin = null) {
        if (extension === 'glb' && mimeType === '') {
            mimeType = 'model/gltf-binary';
        }
        if (mimeType === 'application/json') {
            mimeType = 'text/plain';
        }
        if (mimeType === '') {
            mimeType = 'application/octet-stream';
        }

        const apiRoute = `/_action/${this.getApiBasePath(id)}/upload`;
        const headers = this.getBasicHeaders({ 'Content-Type': mimeType });
        const params = {
            extension,
            fileName,
            aiOrigin,
        };

        return this.httpClient
            .post(apiRoute, data, {
                params,
                headers,
                onUploadProgress: (progressEvent) => {
                    if (!uploadTag) {
                        return;
                    }

                    const total = progressEvent.total ?? data.byteLength ?? 0;
                    this.getListenerForTag(uploadTag).forEach((listener) => {
                        listener(
                            this._createUploadEvent(UploadEvents.UPLOAD_PROGRESS, uploadTag, {
                                targetId: id,
                                loaded: progressEvent.loaded,
                                total,
                            }),
                        );
                    });
                },
                timeout: 0,
            })
            .then((response) => {
                return ApiService.handleResponse(response);
            });
    }

    uploadMediaFromUrl(id, url, extension, fileName = id) {
        const apiRoute = `/_action/${this.getApiBasePath(id)}/upload`;
        const headers = this.getBasicHeaders({
            'Content-Type': 'application/json',
        });
        const params = {
            extension,
            fileName,
        };

        const body = JSON.stringify({ url });

        return this.httpClient
            .post(apiRoute, body, {
                params,
                headers,
                timeout: 0,
            })
            .then((response) => {
                return ApiService.handleResponse(response);
            });
    }

    renameMedia(id, fileName) {
        const apiRoute = `/_action/${this.getApiBasePath(id)}/rename`;
        return this.httpClient
            .post(
                apiRoute,
                JSON.stringify({
                    fileName,
                }),
                {
                    params: {},
                    headers: this.getBasicHeaders(),
                },
            )
            .then((response) => {
                return ApiService.handleResponse(response);
            });
    }

    provideName(fileName, extension, mediaId = null) {
        const apiRoute = `/_action/${this.getApiBasePath()}/provide-name`;
        return this.httpClient
            .get(apiRoute, {
                params: { fileName, extension, mediaId },
                headers: this.getBasicHeaders(),
            })
            .then((response) => {
                return ApiService.handleResponse(response);
            });
    }

    assignVideoCover(videoId, coverMediaId) {
        const apiRoute = `/_action/${this.getApiBasePath(videoId)}/video-cover`;

        return this.httpClient
            .post(
                apiRoute,
                JSON.stringify({
                    coverMediaId,
                }),
                {
                    headers: this.getBasicHeaders(),
                },
            )
            .then((response) => {
                return ApiService.handleResponse(response);
            });
    }

    convertCaptionFile(subRipMediaId) {
        const apiRoute = `/_action/${this.getApiBasePath(subRipMediaId)}/convert-caption-file`;

        return this.httpClient
            .post(apiRoute, null, {
                headers: this.getBasicHeaders(),
            })
            .then((response) => {
                return ApiService.handleResponse(response);
            });
    }

    getVideoCaptionFile(captionMediaId) {
        const apiRoute = `/_action/${this.getApiBasePath(captionMediaId)}/video-caption-file`;

        return this.httpClient
            .get(apiRoute, {
                responseType: 'text',
                headers: this.getBasicHeaders(),
            })
            .then((response) => {
                return ApiService.handleResponse(response);
            });
    }

    assignVideoCaptions(videoId, captions) {
        const apiRoute = `/_action/${this.getApiBasePath(videoId)}/video-captions`;

        return this.httpClient
            .post(
                apiRoute,
                JSON.stringify({
                    captions,
                }),
                {
                    headers: this.getBasicHeaders(),
                },
            )
            .then((response) => {
                return ApiService.handleResponse(response);
            });
    }

    async getDefaultFolderId(entity) {
        const { Criteria } = Shopware.Data;

        const defaultFolderRepository = Shopware.Service('repositoryFactory').create('media_default_folder');

        const criteria = new Criteria(1, 1).addFilter(Criteria.equals('entity', entity));

        const items = await defaultFolderRepository.search(criteria, {
            cacheKey: ['media-default-folder', entity],
        });

        if (items.length !== 1) {
            return null;
        }

        const defaultFolder = items[0];

        if (defaultFolder.folder?.id) {
            return defaultFolder.folder.id;
        }

        return null;
    }

    downloadMedia(mediaId) {
        const apiRoute = `/_action/${this.getApiBasePath(mediaId)}/download`;

        return this.httpClient
            .get(apiRoute, {
                responseType: 'blob',
                headers: this.getBasicHeaders(),
            })
            .then((response) => {
                return ApiService.handleResponse(response);
            });
    }

    prepareDownloadMedia(mediaId) {
        const apiRoute = `/_action/${this.getApiBasePath(mediaId)}/download/prepare`;

        return this.httpClient
            .get(apiRoute, {
                headers: this.getBasicHeaders(),
            })
            .then((response) => {
                return ApiService.handleResponse(response);
            });
    }
}

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export { MediaApiService as default, UploadEvents };
