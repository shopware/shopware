/**
 * @sw-package discovery
 */
import Axios from 'axios';
import MediaPresignedUploadApiService from 'src/core/service/api/media-presigned-upload.api.service';
import createLoginService from 'src/core/service/login.service';
import createHTTPClient from 'src/core/factory/http.factory';
import detectAiOrigin from 'src/core/helper/ai-origin.helper';

jest.mock('src/core/helper/ai-origin.helper', () => jest.fn(() => Promise.resolve(null)));

jest.mock('axios', () => {
    const mockPut = jest.fn().mockResolvedValue({});
    return {
        __esModule: true,
        default: {
            ...jest.requireActual('axios'),
            create: jest.fn(() => ({ put: mockPut })),
        },
    };
});

function getMediaPresignedUploadApiService(client = null, loginService = null) {
    if (client === null) {
        client = createHTTPClient();
    }

    if (loginService === null) {
        loginService = createLoginService(client, Shopware.Context.api);
    }

    return new MediaPresignedUploadApiService(client, loginService);
}

describe('mediaPresignedUploadService', () => {
    it('is registered correctly', () => {
        const service = getMediaPresignedUploadApiService();
        expect(service).toBeInstanceOf(MediaPresignedUploadApiService);
        expect(service.name).toBe('mediaPresignedUploadService');
    });

    it('prepareUpload sends correct payload', async () => {
        const service = getMediaPresignedUploadApiService();
        const postSpy = jest.spyOn(service.httpClient, 'post').mockResolvedValue({
            data: {
                mediaId: 'media-123',
                url: 'https://s3.example.com/presigned',
                path: 'media/ab/cd/test.jpg',
                expiresAt: '2026-02-10T12:00:00+00:00',
            },
        });

        const result = await service.prepareUpload({
            fileName: 'test',
            extension: 'jpg',
            mimeType: 'image/jpeg',
            mediaFolderId: 'folder-123',
            isPrivate: false,
            fileSize: 2048,
        });

        expect(postSpy).toHaveBeenCalledWith(
            '/_action/media/presign-upload',
            JSON.stringify({
                fileName: 'test',
                extension: 'jpg',
                mimeType: 'image/jpeg',
                mediaFolderId: 'folder-123',
                private: false,
                mediaId: null,
                fileSize: 2048,
            }),
            expect.objectContaining({ headers: expect.any(Object) }),
        );
        expect(result.mediaId).toBe('media-123');
        expect(result.url).toBe('https://s3.example.com/presigned');
    });

    it('uploadToPresignedUrl uses clean Axios client with correct config', async () => {
        const s3Client = Axios.create();
        const service = getMediaPresignedUploadApiService();
        const file = new File(['content'], 'test.jpg', { type: 'image/jpeg' });

        await service.uploadToPresignedUrl('https://s3.example.com/presigned', file, 'image/jpeg');

        expect(s3Client.put).toHaveBeenCalledWith(
            'https://s3.example.com/presigned',
            file,
            expect.objectContaining({
                headers: { 'Content-Type': 'image/jpeg' },
                timeout: 0,
            }),
        );
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/issues/17827
     */
    it('uploadToPresignedUrl appends charset=utf-8 for text-based mime types', async () => {
        const s3Client = Axios.create();
        const service = getMediaPresignedUploadApiService();
        const file = new File(['Schöppingen'], 'umlauts.txt', { type: 'text/plain' });

        await service.uploadToPresignedUrl('https://s3.example.com/presigned', file, 'text/plain');

        expect(s3Client.put).toHaveBeenCalledWith(
            'https://s3.example.com/presigned',
            file,
            expect.objectContaining({
                headers: { 'Content-Type': 'text/plain; charset=utf-8' },
                timeout: 0,
            }),
        );
    });

    it('uploadToPresignedUrl passes progress callback as onUploadProgress', async () => {
        const s3Client = Axios.create();
        const service = getMediaPresignedUploadApiService();
        const file = new File(['content'], 'test.jpg', { type: 'image/jpeg' });
        const onProgress = jest.fn();

        await service.uploadToPresignedUrl('https://s3.example.com/presigned', file, 'image/jpeg', onProgress);

        expect(s3Client.put).toHaveBeenCalledWith(
            'https://s3.example.com/presigned',
            file,
            expect.objectContaining({
                onUploadProgress: expect.any(Function),
            }),
        );
    });

    it('finalizeUpload sends correct payload without dimensions', async () => {
        const service = getMediaPresignedUploadApiService();
        const postSpy = jest.spyOn(service.httpClient, 'post').mockResolvedValue({
            data: { mediaId: 'media-123' },
        });

        const result = await service.finalizeUpload('media-123', {
            fileName: 'test',
            extension: 'jpg',
            mimeType: 'image/jpeg',
            path: 'media/ab/cd/test.jpg',
        });

        expect(postSpy).toHaveBeenCalledWith(
            '/_action/media/media-123/finalize-upload',
            JSON.stringify({
                fileName: 'test',
                extension: 'jpg',
                mimeType: 'image/jpeg',
                path: 'media/ab/cd/test.jpg',
            }),
            expect.objectContaining({ headers: expect.any(Object) }),
        );
        expect(result.mediaId).toBe('media-123');
    });

    it('finalizeUpload includes dimensions when provided', async () => {
        const service = getMediaPresignedUploadApiService();
        const postSpy = jest.spyOn(service.httpClient, 'post').mockResolvedValue({
            data: { mediaId: 'media-123' },
        });

        await service.finalizeUpload('media-123', {
            fileName: 'test',
            extension: 'jpg',
            mimeType: 'image/jpeg',
            path: 'media/ab/cd/test.jpg',
            width: 1920,
            height: 1080,
        });

        expect(postSpy).toHaveBeenCalledWith(
            '/_action/media/media-123/finalize-upload',
            JSON.stringify({
                fileName: 'test',
                extension: 'jpg',
                mimeType: 'image/jpeg',
                path: 'media/ab/cd/test.jpg',
                width: 1920,
                height: 1080,
            }),
            expect.objectContaining({ headers: expect.any(Object) }),
        );
    });

    it('getImageDimensions returns null for non-image files', async () => {
        const service = getMediaPresignedUploadApiService();
        const file = new File(['content'], 'doc.pdf', { type: 'application/pdf' });

        const result = await service.getImageDimensions(file);
        expect(result).toBeNull();
    });

    it('getImageDimensions returns null for SVG files', async () => {
        const service = getMediaPresignedUploadApiService();
        const file = new File(['<svg></svg>'], 'icon.svg', { type: 'image/svg+xml' });

        const result = await service.getImageDimensions(file);
        expect(result).toBeNull();
    });

    /** @characterization */
    it('sends the AI origin the file declares when the upload is finalized', async () => {
        detectAiOrigin.mockResolvedValueOnce('ai_modified');
        const service = getMediaPresignedUploadApiService();
        jest.spyOn(service, 'prepareUpload').mockResolvedValue({
            mediaId: 'media-123',
            url: 'https://s3/upload',
            path: 'p',
        });
        jest.spyOn(service, 'getImageDimensions').mockResolvedValue(null);
        jest.spyOn(service, 'uploadToPresignedUrl').mockResolvedValue({});
        const post = jest.spyOn(service.httpClient, 'post').mockResolvedValue({ data: { mediaId: 'media-123' } });
        const file = new File(['image'], 'image.jpg', { type: 'image/jpeg' });

        await service.runUploads('tag', [file], {}, { getListeners: () => [], createEvent: jest.fn() });

        expect(detectAiOrigin).toHaveBeenCalledWith(file);
        expect(post).toHaveBeenCalledWith(
            '/_action/media/media-123/finalize-upload',
            expect.any(String),
            expect.any(Object),
        );
        expect(JSON.parse(post.mock.calls[0][1])).toEqual({
            fileName: 'image',
            extension: 'jpg',
            mimeType: 'image/jpeg',
            path: 'p',
            aiOrigin: 'ai_modified',
        });
    });
});
