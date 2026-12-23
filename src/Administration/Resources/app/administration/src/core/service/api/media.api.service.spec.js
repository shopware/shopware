/**
 * @sw-package buyers-experience
 */
import MediaApiService, { UploadEvents } from 'src/core/service/api/media.api.service';
import createLoginService from 'src/core/service/login.service';
import createHTTPClient from 'src/core/factory/http.factory';
import detectAiOrigin from 'src/core/helper/ai-origin.helper';

jest.mock('src/core/helper/ai-origin.helper', () => jest.fn(() => Promise.resolve(null)));

const uploadTaskMock = {
    running: false,
    src: File,
    uploadTag: 'upload-tag-sw-media-index',
    targetId: 'aaaef50651e04f59bbc9c309b5110e23',
    fileName: 'my-demo-image',
    extension: 'jpg',
    error: null,
    successAmount: 0,
    failureAmount: 1,
    totalAmount: 1,
};

function getMediaApiService(client = null, loginService = null) {
    if (client === null) {
        client = createHTTPClient();
    }

    if (loginService === null) {
        loginService = createLoginService(client, Shopware.Context.api);
    }

    return new MediaApiService(client, loginService);
}

describe('storeService', () => {
    it('is registered correctly', async () => {
        expect(getMediaApiService()).toBeInstanceOf(MediaApiService);
    });

    it('handles keeping files', async () => {
        const mediaApiService = getMediaApiService();
        const callback = jest.fn();
        const keepTask = {
            ...uploadTaskMock,
            originalTargetId: 'original-target-id',
        };
        const event = mediaApiService._createUploadEvent('media-upload-finish', keepTask.uploadTag, {
            targetId: keepTask.targetId,
            originalTargetId: keepTask.originalTargetId,
            successAmount: 0,
            failureAmount: 0,
            totalAmount: 0,
            customMessage: 'global.sw-media-upload.notification.assigned.message',
        });
        mediaApiService.addListener(keepTask.uploadTag, callback);

        mediaApiService.keepFile(keepTask.uploadTag, keepTask);

        expect(callback).toHaveBeenCalledWith(event);
    });

    it('uploadMediaById with glb-file extension and detected Content-Type is empty will set Content-Type to `model/gltf-binary`', () => {
        const mediaApiService = getMediaApiService();
        const httpClientPostSpy = jest.spyOn(mediaApiService.httpClient, 'post').mockResolvedValue({ data: {} });

        mediaApiService.uploadMediaById('test', '', {}, 'glb', 'test');

        expect(httpClientPostSpy.mock.calls[0][2].headers['Content-Type']).toBe('model/gltf-binary');
    });

    it('emits upload progress events when onUploadProgress fires', async () => {
        const mediaApiService = getMediaApiService();
        const callback = jest.fn();

        mediaApiService.addListener('upload-tag', callback);

        const httpClientPostSpy = jest
            .spyOn(mediaApiService.httpClient, 'post')
            .mockImplementation((route, data, config) => {
                config.onUploadProgress({
                    loaded: 5,
                    total: 10,
                });

                return Promise.resolve({ data: null });
            });

        await mediaApiService.uploadMediaById('test-id', 'image/png', new ArrayBuffer(10), 'png', 'test', 'upload-tag');

        expect(callback).toHaveBeenCalledWith({
            action: UploadEvents.UPLOAD_PROGRESS,
            uploadTag: 'upload-tag',
            payload: {
                targetId: 'test-id',
                loaded: 5,
                total: 10,
            },
        });

        mediaApiService.removeListener('upload-tag', callback);
        httpClientPostSpy.mockRestore();
    });

    it('test getDefaultFolderId without result', async () => {
        const mediaApiService = getMediaApiService();

        const spyRepository = jest.spyOn(Shopware.Service('repositoryFactory'), 'create').mockImplementation(() => {
            return {
                search: async () => {
                    return Promise.resolve([]);
                },
            };
        });

        expect(await mediaApiService.getDefaultFolderId('product_download')).toBeNull();

        spyRepository.mockRestore();
    });

    it('test getDefaultFolderId without folder', async () => {
        const mediaApiService = getMediaApiService();

        const spyRepository = jest.spyOn(Shopware.Service('repositoryFactory'), 'create').mockImplementation(() => {
            return {
                search: async () => {
                    return Promise.resolve([
                        {
                            id: 'test',
                        },
                    ]);
                },
            };
        });

        expect(await mediaApiService.getDefaultFolderId('product_download')).toBeNull();

        spyRepository.mockRestore();
    });

    it('test getDefaultFolderId with folder', async () => {
        const mediaApiService = getMediaApiService();

        const search = jest.fn(() =>
            Promise.resolve([
                {
                    id: 'test',
                    folder: {
                        id: 'product_download_id',
                    },
                },
            ]),
        );

        const spyRepository = jest.spyOn(Shopware.Service('repositoryFactory'), 'create').mockImplementation(() => {
            return {
                search,
            };
        });

        expect(await mediaApiService.getDefaultFolderId('product_download')).toBe('product_download_id');
        expect(search).toHaveBeenCalledWith(expect.anything(), {
            cacheKey: ['media-default-folder', 'product_download'],
        });

        spyRepository.mockRestore();
    });

    /**
     * Uploading many media files at once ran all uploads in parallel and overloaded browser and server.
     * @regression
     * @see https://github.com/shopware/shopware/issues/11571
     */
    it('limits concurrent uploads to maxConcurrentUploads', async () => {
        const mediaApiService = getMediaApiService();
        mediaApiService.maxConcurrentUploads = 2;

        let concurrent = 0;
        let maxConcurrent = 0;
        const resolvers = [];

        jest.spyOn(mediaApiService, '_startUpload').mockImplementation(() => {
            concurrent += 1;
            maxConcurrent = Math.max(maxConcurrent, concurrent);

            return new Promise((resolve) => {
                resolvers.push(() => {
                    concurrent -= 1;
                    resolve();
                });
            });
        });

        const tag = 'test-concurrency';
        for (let i = 0; i < 6; i++) {
            mediaApiService.addUpload(tag, {
                src: new File([''], `file-${i}.jpg`),
                targetId: `id-${i}`,
                fileName: `file-${i}`,
                extension: 'jpg',
            });
        }

        const uploadPromise = mediaApiService.runUploads(tag);

        // Wait for the initial workers to start
        await new Promise(process.nextTick);

        // Only 2 should be running concurrently
        expect(concurrent).toBe(2);
        expect(maxConcurrent).toBe(2);

        // Resolve first two uploads
        resolvers.shift()();
        resolvers.shift()();
        await new Promise(process.nextTick);

        // Next two should have started
        expect(concurrent).toBe(2);
        expect(maxConcurrent).toBe(2);

        // Resolve remaining uploads
        while (resolvers.length > 0) {
            resolvers.shift()();
            await new Promise(process.nextTick);
        }

        await uploadPromise;
        expect(maxConcurrent).toBe(2);
    });

    it('completes all uploads even with concurrency limit', async () => {
        const mediaApiService = getMediaApiService();
        mediaApiService.maxConcurrentUploads = 3;

        const completed = [];
        jest.spyOn(mediaApiService, '_startUpload').mockImplementation((task) => {
            completed.push(task.targetId);
            return Promise.resolve();
        });

        const tag = 'test-complete-all';
        const totalFiles = 10;
        for (let i = 0; i < totalFiles; i++) {
            mediaApiService.addUpload(tag, {
                src: new File([''], `file-${i}.jpg`),
                targetId: `id-${i}`,
                fileName: `file-${i}`,
                extension: 'jpg',
            });
        }

        await mediaApiService.runUploads(tag);
        expect(completed).toHaveLength(totalFiles);
    });

    it('fires UPLOAD_FINISHED events with correct counts during concurrent uploads', async () => {
        const mediaApiService = getMediaApiService();
        mediaApiService.maxConcurrentUploads = 2;

        jest.spyOn(mediaApiService, '_startUpload').mockResolvedValue();

        const events = [];
        const tag = 'test-events';
        mediaApiService.addListener(tag, (event) => {
            if (event.action === UploadEvents.UPLOAD_FINISHED) {
                events.push(event.payload);
            }
        });

        for (let i = 0; i < 4; i++) {
            mediaApiService.addUpload(tag, {
                src: new File([''], `file-${i}.jpg`),
                targetId: `id-${i}`,
                fileName: `file-${i}`,
                extension: 'jpg',
            });
        }

        await mediaApiService.runUploads(tag);

        expect(events).toHaveLength(4);
        events.forEach((payload) => {
            expect(payload.totalAmount).toBe(4);
        });
        // Last event should have all uploads as successful
        expect(events[events.length - 1].successAmount).toBe(4);
        expect(events[events.length - 1].failureAmount).toBe(0);
    });

    it('continues processing after a failed upload', async () => {
        const mediaApiService = getMediaApiService();
        mediaApiService.maxConcurrentUploads = 2;

        jest.spyOn(mediaApiService, '_startUpload').mockImplementation((task) => {
            if (task.targetId === 'id-1') {
                return Promise.reject(new Error('upload failed'));
            }
            return Promise.resolve();
        });

        const finishedIds = [];
        const failedIds = [];
        const tag = 'test-errors';
        mediaApiService.addListener(tag, (event) => {
            if (event.action === UploadEvents.UPLOAD_FINISHED) {
                finishedIds.push(event.payload.targetId);
            }
            if (event.action === UploadEvents.UPLOAD_FAILED) {
                failedIds.push(event.payload.targetId);
            }
        });

        for (let i = 0; i < 4; i++) {
            mediaApiService.addUpload(tag, {
                src: new File([''], `file-${i}.jpg`),
                targetId: `id-${i}`,
                fileName: `file-${i}`,
                extension: 'jpg',
            });
        }

        await mediaApiService.runUploads(tag);

        expect(failedIds).toEqual(['id-1']);
        expect(finishedIds).toHaveLength(3);
        expect(finishedIds).toContain('id-0');
        expect(finishedIds).toContain('id-2');
        expect(finishedIds).toContain('id-3');
    });

    /**
     * A URL upload sends no progress event, so listeners could not tell when it started.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23747#discussion_r4838749390
     */
    it('emits an upload progress event before an upload starts', async () => {
        const mediaApiService = getMediaApiService();
        const events = [];
        const tag = 'test-start';
        mediaApiService.addListener(tag, (event) => {
            events.push(event);
        });

        let eventCountOnStart = null;
        jest.spyOn(mediaApiService, '_startUpload').mockImplementation(() => {
            eventCountOnStart = events.length;
            return Promise.resolve();
        });

        mediaApiService.addUpload(tag, {
            src: new URL('https://example.com/image.jpg'),
            targetId: 'url-id',
            fileName: 'image',
            extension: 'jpg',
        });
        events.length = 0;

        await mediaApiService.runUploads(tag);

        expect(eventCountOnStart).toBe(1);
        expect(events[0]).toEqual({
            action: UploadEvents.UPLOAD_PROGRESS,
            uploadTag: tag,
            payload: {
                targetId: 'url-id',
                loaded: 0,
                total: 0,
            },
        });
        expect(events[1].action).toBe(UploadEvents.UPLOAD_FINISHED);
    });

    /**
     * A picked file removed without uploading stayed as running in the upload status.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23747#discussion_r4838749405
     */
    it('emits an upload cancel event for each upload removed by tag', () => {
        const mediaApiService = getMediaApiService();
        const removedTagListener = jest.fn();
        const otherTagListener = jest.fn();
        mediaApiService.addListener('removed-tag', removedTagListener);
        mediaApiService.addListener('other-tag', otherTagListener);

        ['id-0', 'id-1'].forEach((targetId) => {
            mediaApiService.addUpload('removed-tag', {
                src: new File([''], `${targetId}.jpg`),
                targetId,
                fileName: targetId,
                extension: 'jpg',
            });
        });
        mediaApiService.addUpload('other-tag', {
            src: new File([''], 'id-2.jpg'),
            targetId: 'id-2',
            fileName: 'id-2',
            extension: 'jpg',
        });
        removedTagListener.mockClear();
        otherTagListener.mockClear();

        mediaApiService.removeByTag('removed-tag');

        const canceledTargetIds = removedTagListener.mock.calls.map(([event]) => {
            expect(event.action).toBe(UploadEvents.UPLOAD_CANCELED);
            expect(event.uploadTag).toBe('removed-tag');

            return event.payload.data.targetId;
        });
        expect(canceledTargetIds).toEqual(['id-0', 'id-1']);
        expect(otherTagListener).not.toHaveBeenCalled();
        expect(mediaApiService.uploads.map((upload) => upload.targetId)).toEqual(['id-2']);

        mediaApiService.removeListener('removed-tag', removedTagListener);
        mediaApiService.removeListener('other-tag', otherTagListener);
    });

    it('resolves immediately when no uploads are queued', async () => {
        const mediaApiService = getMediaApiService();
        const result = await mediaApiService.runUploads('non-existent-tag');
        expect(result).toBeUndefined();
    });

    it('uses default maxConcurrentUploads of 5', () => {
        const mediaApiService = getMediaApiService();
        expect(mediaApiService.maxConcurrentUploads).toBe(5);
    });

    /** @characterization */
    it('converts a SubRip caption file via API route', async () => {
        const mediaApiService = getMediaApiService();
        const httpClientPostSpy = jest.spyOn(mediaApiService.httpClient, 'post').mockResolvedValue({
            data: { mediaId: 'web-vtt-id' },
        });

        const response = await mediaApiService.convertCaptionFile('srt-id');

        expect(response).toEqual({ mediaId: 'web-vtt-id' });
        expect(httpClientPostSpy).toHaveBeenCalledWith(
            '/_action/media/srt-id/convert-caption-file',
            null,
            expect.objectContaining({
                headers: expect.objectContaining({ Authorization: expect.any(String) }),
            }),
        );
    });

    /** @characterization */
    it('reads the text of a caption file via API route', async () => {
        const mediaApiService = getMediaApiService();
        const httpClientGetSpy = jest.spyOn(mediaApiService.httpClient, 'get').mockResolvedValue({
            data: 'WEBVTT',
        });

        const content = await mediaApiService.getVideoCaptionFile('caption-id');

        expect(content).toBe('WEBVTT');
        expect(httpClientGetSpy).toHaveBeenCalledWith(
            '/_action/media/caption-id/video-caption-file',
            expect.objectContaining({
                responseType: 'text',
                headers: expect.objectContaining({ Authorization: expect.any(String) }),
            }),
        );
    });

    /** @characterization */
    it('assigns video captions via API route', async () => {
        const mediaApiService = getMediaApiService();
        const httpClientPostSpy = jest.spyOn(mediaApiService.httpClient, 'post').mockResolvedValue({
            data: null,
        });
        const captions = [{ mediaId: 'caption-id', language: 'en', label: null, default: true }];

        await mediaApiService.assignVideoCaptions('media-id', captions);

        expect(httpClientPostSpy).toHaveBeenCalledWith(
            '/_action/media/media-id/video-captions',
            JSON.stringify({ captions }),
            expect.objectContaining({
                headers: expect.objectContaining({ Authorization: expect.any(String) }),
            }),
        );
    });

    it('assigns video cover via API route', async () => {
        const mediaApiService = getMediaApiService();
        const httpClientPostSpy = jest.spyOn(mediaApiService.httpClient, 'post').mockResolvedValue({
            data: null,
        });

        await mediaApiService.assignVideoCover('media-id', 'cover-id');

        expect(httpClientPostSpy).toHaveBeenCalledWith(
            '/_action/media/media-id/video-cover',
            JSON.stringify({ coverMediaId: 'cover-id' }),
            expect.objectContaining({
                headers: expect.objectContaining({ Authorization: expect.any(String) }),
            }),
        );
    });

    it('downloads media as blob via API route', async () => {
        const mediaApiService = getMediaApiService();
        const mediaBlob = new Blob(['media-content']);
        const httpClientGetSpy = jest.spyOn(mediaApiService.httpClient, 'get').mockResolvedValue({
            data: mediaBlob,
        });

        const response = await mediaApiService.downloadMedia('media-id');

        expect(response).toBe(mediaBlob);
        expect(httpClientGetSpy).toHaveBeenCalledWith(
            '/_action/media/media-id/download',
            expect.objectContaining({
                responseType: 'blob',
                headers: expect.objectContaining({
                    Authorization: expect.any(String),
                    'Content-Type': 'application/json',
                }),
            }),
        );
    });

    it('prepares media download via API route', async () => {
        const mediaApiService = getMediaApiService();
        const responsePayload = { type: 'external', url: 'https://cdn.example.test/download' };
        const httpClientGetSpy = jest.spyOn(mediaApiService.httpClient, 'get').mockResolvedValue({
            data: responsePayload,
        });

        const response = await mediaApiService.prepareDownloadMedia('media-id');

        expect(response).toBe(responsePayload);
        expect(httpClientGetSpy).toHaveBeenCalledWith(
            '/_action/media/media-id/download/prepare',
            expect.objectContaining({
                headers: expect.objectContaining({
                    Authorization: expect.any(String),
                    'Content-Type': 'application/json',
                }),
            }),
        );
    });

    /** @characterization */
    it('sends the AI origin the file declares with the upload', async () => {
        detectAiOrigin.mockResolvedValueOnce('ai_generated');
        const mediaApiService = getMediaApiService();
        const post = jest.spyOn(mediaApiService.httpClient, 'post').mockResolvedValue({ data: {} });
        const file = new File(['image'], 'image.jpg', { type: 'image/jpeg' });

        await mediaApiService._startUpload({ ...uploadTaskMock, src: file });

        expect(detectAiOrigin).toHaveBeenCalledWith(file);
        expect(post.mock.calls[0][2].params).toEqual({
            extension: uploadTaskMock.extension,
            fileName: uploadTaskMock.fileName,
            aiOrigin: 'ai_generated',
        });
    });

    /** @characterization */
    it('sends no AI origin for a file that declares none', async () => {
        detectAiOrigin.mockResolvedValueOnce(null);
        const mediaApiService = getMediaApiService();
        const post = jest.spyOn(mediaApiService.httpClient, 'post').mockResolvedValue({ data: {} });

        await mediaApiService._startUpload({
            ...uploadTaskMock,
            src: new File(['image'], 'image.jpg', { type: 'image/jpeg' }),
        });

        expect(post.mock.calls[0][2].params).toEqual({
            extension: uploadTaskMock.extension,
            fileName: uploadTaskMock.fileName,
            aiOrigin: null,
        });
    });
});
