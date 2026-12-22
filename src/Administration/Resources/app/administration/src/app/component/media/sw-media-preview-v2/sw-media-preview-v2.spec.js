/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import { deepMergeObject } from 'src/core/service/utils/object.utils';

describe('src/app/asyncComponent/media/sw-media-preview-v2', () => {
    let originalMediaLoad;

    beforeAll(() => {
        originalMediaLoad = HTMLMediaElement.prototype.load;
        HTMLMediaElement.prototype.load = jest.fn();
    });

    afterAll(() => {
        HTMLMediaElement.prototype.load = originalMediaLoad;
    });

    const createWrapper = async (componentConfig = {}) => {
        const config = {
            props: {
                source: {
                    fileName: 'example',
                    fileExtension: 'jpg',
                },
            },
            global: {
                provide: {
                    repositoryFactory: {
                        create: () => ({
                            create: () => {
                                return Promise.resolve();
                            },
                            get: () => {
                                return Promise.resolve();
                            },
                            search: () => {
                                return Promise.resolve();
                            },
                        }),
                    },
                },
            },
        };

        return mount(
            await wrapTestComponent('sw-media-preview-v2', { sync: true }),
            deepMergeObject(config, componentConfig),
        );
    };

    it.deprecated('v6.8.0.0')('should render broken icon when file type is unknown', async () => {
        const wrapper = await createWrapper();
        await wrapper.setProps({
            mediaIsPrivate: false,
        });
        await wrapper.setData({
            imagePreviewFailed: true,
            trueSource: { mimeType: null, thumbnails: [] },
        });
        await flushPromises();
        wrapper.vm.showEvent();
        await flushPromises();

        expect(`${wrapper.vm.$options.placeholderThumbnailsBasePath}icons-multicolor-file-thumbnail-broken.svg`).toContain(
            wrapper.find('.sw-media-preview-v2__item').attributes('src'),
        );
    });

    it.deprecated('v6.8.0.0')('should render normal icon when image preview failed and media is private', async () => {
        const wrapper = await createWrapper();
        await wrapper.setProps({
            mediaIsPrivate: true,
        });
        await wrapper.setData({
            imagePreviewFailed: true,
            trueSource: { mimeType: 'image/jpg', thumbnails: [] },
        });
        await flushPromises();
        wrapper.vm.showEvent();
        await flushPromises();

        expect(`${wrapper.vm.$options.placeholderThumbnailsBasePath}icons-multicolor-file-thumbnail-normal.svg`).toContain(
            wrapper.find('.sw-media-preview-v2__item').attributes('src'),
        );
    });

    it('should render lock icon when width is greater than 40px', async () => {
        const wrapper = await createWrapper();
        await wrapper.setProps({
            mediaIsPrivate: true,
        });
        await wrapper.setData({
            imagePreviewFailed: true,
            trueSource: { mimeType: 'image/jpg', thumbnails: [] },
            width: 41,
        });
        await flushPromises();
        wrapper.vm.showEvent();
        await flushPromises();

        expect(wrapper.find('.sw-media-preview-v2__locked-icon').exists()).toBe(true);
    });

    it('should not render lock icon when width is smaller 40px', async () => {
        const wrapper = await createWrapper();
        await wrapper.setProps({
            mediaIsPrivate: true,
        });
        await wrapper.setData({
            imagePreviewFailed: true,
            trueSource: { mimeType: 'image/jpg', thumbnails: [] },
            width: 39,
        });
        await flushPromises();
        wrapper.vm.showEvent();
        await flushPromises();

        expect(wrapper.find('.sw-media-preview-v2__locked-icon').exists()).toBe(false);
    });

    it.deprecated('v6.8.0.0')('should render correct icon for all defined file types', async () => {
        const fileTypes = {
            'application/adobe.illustrator': 'icons-multicolor-file-thumbnail-ai',
            'application/illustrator': 'icons-multicolor-file-thumbnail-ai',
            'application/postscript': 'icons-multicolor-file-thumbnail-ai',
            'application/msword': 'icons-multicolor-file-thumbnail-doc',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document': 'icons-multicolor-file-thumbnail-doc',
            'application/pdf': 'icons-multicolor-file-thumbnail-pdf',
            'application/vnd.ms-excel': 'icons-multicolor-file-thumbnail-xls',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet': 'icons-multicolor-file-thumbnail-xls',
            'application/vnd.ms-powerpoint': 'icons-multicolor-file-thumbnail-ppt',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation':
                'icons-multicolor-file-thumbnail-ppt',
            'video/x-msvideo': 'icons-multicolor-file-thumbnail-avi',
            'video/quicktime': 'icons-multicolor-file-thumbnail-mov',
            'video/mp4': 'icons-multicolor-file-thumbnail-mp4',
            'text/csv': 'icons-multicolor-file-thumbnail-csv',
            'text/plain': 'icons-multicolor-file-thumbnail-txt',
            'image/gif': 'icons-multicolor-file-thumbnail-gif',
            'image/jpeg': 'icons-multicolor-file-thumbnail-jpg',
            'image/svg+xml': 'icons-multicolor-file-thumbnail-svg',
            'model/gltf-binary': 'icons-multicolor-file-thumbnail-glb',
            unknown: 'icons-multicolor-file-thumbnail-normal',
        };

        await Promise.all(
            Object.keys(fileTypes).map(async (type) => {
                const wrapper = await createWrapper();
                await wrapper.setProps({
                    mediaIsPrivate: true,
                });
                await wrapper.setData({
                    imagePreviewFailed: true,
                    trueSource: { mimeType: type, thumbnails: [] },
                });
                await flushPromises();
                wrapper.vm.showEvent();
                await flushPromises();

                expect(`${wrapper.vm.$options.placeholderThumbnailsBasePath}${fileTypes[type]}.svg`).toContain(
                    wrapper.find('.sw-media-preview-v2__item').attributes('src'),
                );
            }),
        );
    });

    it('should handle relative path sources', async () => {
        const wrapper = await createWrapper({
            props: {
                source: '/bundles/administration/static/img/cms/preview_mountain_large.webp',
            },
            global: {
                provide: {
                    repositoryFactory: {
                        create: () => ({
                            get: () => {
                                return Promise.reject();
                            },
                        }),
                    },
                },
            },
        });

        expect(wrapper.vm.trueSource).toEqual(wrapper.vm.source);
    });

    it('should handle UUID sources', async () => {
        const expectedFile = {
            fileName: 'example',
            fileExtension: 'jpg',
        };

        const wrapper = await createWrapper({
            props: {
                source: '0dbfb95b662a410f9ca134f8f2a60d5e',
            },
            global: {
                provide: {
                    repositoryFactory: {
                        create: () => ({
                            get: () => {
                                return Promise.resolve(expectedFile);
                            },
                        }),
                    },
                },
            },
        });

        expect(wrapper.vm.trueSource).toEqual(expectedFile);
    });

    it('previewUrl function should handle relative paths', async () => {
        const wrapper = await createWrapper({
            props: {
                source: '/bundles/administration/static/img/cms/preview_mountain_large.webp',
            },
            global: {
                provide: {
                    repositoryFactory: {
                        create: () => ({
                            get: () => {
                                return Promise.reject();
                            },
                        }),
                    },
                },
            },
        });

        expect(wrapper.vm.previewUrl).toEqual(wrapper.vm.source);
    });

    it('should return an empty string if trueSource has no thumbnails', async () => {
        const wrapper = await createWrapper();
        await wrapper.setData({
            trueSource: { thumbnails: [] },
        });

        expect(wrapper.vm.sourceSet).toBe('');
    });

    it('should return a formatted string of thumbnail sources', async () => {
        const wrapper = await createWrapper();
        await wrapper.setData({
            trueSource: {
                thumbnails: [
                    { url: 'https://example.com/image1.jpg', width: 200 },
                    { url: 'https://example.com/image2.jpg', width: 400 },
                ],
            },
        });

        expect(wrapper.vm.sourceSet).toBe('https://example.com/image1.jpg 200w, https://example.com/image2.jpg 400w');
    });

    it('should return an empty string if trueSource is a file', async () => {
        const wrapper = await createWrapper();
        const trueSource = new File([''], 'example.jpg', { type: 'image/jpg' });
        trueSource.thumbnails = [];

        await wrapper.setData({ trueSource });

        expect(wrapper.vm.sourceSet).toBe('');
    });

    it('should return an empty string if trueSource is a URL', async () => {
        const wrapper = await createWrapper();
        const trueSource = new URL('https://example.com/image.jpg');
        trueSource.thumbnails = [];

        await wrapper.setData({ trueSource });

        expect(wrapper.vm.sourceSet).toBe('');
    });

    it.each([
        { mimeType: 'video/quicktime', shouldShowWarning: true },
        { mimeType: 'video/mp4', shouldShowWarning: false },
    ])(
        'should show warning icon if video format is not supported (type: $mimeType, shouldShowWarning: $shouldShowWarning)',
        async ({ mimeType, shouldShowWarning }) => {
            const wrapper = await createWrapper();
            await wrapper.setData({
                imagePreviewFailed: true,
                trueSource: { mimeType, thumbnails: [] },
            });
            await flushPromises();

            const warningIcon = wrapper.find('.sw-media-preview-v2__warning-icon');
            expect(warningIcon.exists()).toBe(shouldShowWarning);
        },
    );

    it('uses video cover poster and preload none when cover exists', async () => {
        const wrapper = await createWrapper({
            props: {
                source: {
                    mimeType: 'video/mp4',
                    url: 'video-url',
                    extensions: {
                        videoCoverMedia: { url: 'cover-url' },
                    },
                },
            },
        });

        await flushPromises();

        const videoElement = wrapper.find('video');
        expect(videoElement.attributes('poster')).toBe('cover-url');
        expect(videoElement.attributes('preload')).toBe('none');
    });

    it('falls back to metadata preload when no cover exists', async () => {
        const wrapper = await createWrapper({
            props: {
                source: {
                    mimeType: 'video/mp4',
                    url: 'video-url',
                },
            },
        });

        await flushPromises();

        const videoElement = wrapper.find('video');
        expect(videoElement.attributes('poster')).toBeUndefined();
        expect(videoElement.attributes('preload')).toBe('metadata');
    });

    it('fetches cover media when only metadata id exists', async () => {
        const coverMedia = { id: 'cover-id', url: 'cover-url' };
        const getMock = jest.fn().mockResolvedValue(coverMedia);

        const wrapper = await createWrapper({
            props: {
                source: {
                    id: 'video-id',
                    mimeType: 'video/mp4',
                    metaData: {
                        video: {
                            coverMediaId: 'cover-id',
                        },
                    },
                },
            },
            global: {
                provide: {
                    repositoryFactory: {
                        create: () => ({
                            create: () => Promise.resolve(),
                            get: getMock,
                            search: () => Promise.resolve(),
                        }),
                    },
                },
            },
        });

        await flushPromises();

        expect(getMock).toHaveBeenCalledWith('cover-id', Shopware.Context.api);
        expect(wrapper.vm.videoCoverMedia).toEqual(coverMedia);
    });

    /**
     * The sidebar video preview kept showing the first selected video.
     * @regression
     * @see https://github.com/shopware/shopware/issues/14257
     */
    it('reloads the media element when the preview url changes for video', async () => {
        const wrapper = await createWrapper({
            props: {
                source: {
                    mimeType: 'video/mp4',
                    url: 'video-url-1',
                },
            },
        });

        await flushPromises();

        const reloadSpy = jest.spyOn(wrapper.vm, 'reloadMediaElement');
        reloadSpy.mockClear();

        await wrapper.setData({
            trueSource: {
                mimeType: 'video/mp4',
                url: 'video-url-2',
            },
        });

        await flushPromises();

        expect(reloadSpy).toHaveBeenCalled();
        expect(HTMLMediaElement.prototype.load).toHaveBeenCalled();
    });

    describe('video captions', () => {
        const getVideoCaptionFile = jest.fn();
        const videoWithCaptions = {
            mimeType: 'video/mp4',
            url: 'video-url',
            metaData: {
                video: {
                    captions: [
                        { mediaId: 'de-file', language: 'de', label: null, default: true },
                        { mediaId: 'en-file', language: 'en', label: 'English (US)', default: false },
                    ],
                },
            },
        };

        beforeAll(() => {
            Shopware.Service().register('mediaService', () => ({ getVideoCaptionFile }));
        });

        beforeEach(() => {
            getVideoCaptionFile.mockReset();
            getVideoCaptionFile.mockResolvedValue('WEBVTT');
            Shopware.Store.get('session').currentLocale = 'en-GB';
            window.URL.createObjectURL = jest.fn((blob) => `blob:${blob.type}`);
            window.URL.revokeObjectURL = jest.fn();
        });

        /** @characterization */
        it('offers the captions of a video in the player with controls', async () => {
            const wrapper = await createWrapper({ props: { source: videoWithCaptions, showControls: true } });
            await flushPromises();

            const tracks = wrapper.findAll('track');

            expect(getVideoCaptionFile.mock.calls).toEqual([['de-file'], ['en-file']]);
            expect(tracks.map((track) => track.attributes('srclang'))).toEqual(['de', 'en']);
            expect(tracks.map((track) => track.attributes('label'))).toEqual(['German', 'English (US)']);
            expect(tracks.map((track) => track.attributes('src'))).toEqual(['blob:text/vtt', 'blob:text/vtt']);
            expect(tracks[0].attributes('default')).toBeDefined();
            expect(tracks[1].attributes('default')).toBeUndefined();
        });

        /** @characterization */
        it('does not load captions for previews without controls', async () => {
            const wrapper = await createWrapper({ props: { source: videoWithCaptions } });
            await flushPromises();

            expect(getVideoCaptionFile).not.toHaveBeenCalled();
            expect(wrapper.find('track').exists()).toBe(false);
        });

        /** @characterization */
        it('leaves out captions that cannot be loaded', async () => {
            getVideoCaptionFile.mockRejectedValueOnce(new Error('failed'));

            const wrapper = await createWrapper({ props: { source: videoWithCaptions, showControls: true } });
            await flushPromises();

            expect(wrapper.findAll('track').map((track) => track.attributes('srclang'))).toEqual(['en']);
        });

        /** @characterization */
        it('releases the caption files when the preview is removed', async () => {
            const wrapper = await createWrapper({ props: { source: videoWithCaptions, showControls: true } });
            await flushPromises();

            wrapper.unmount();

            expect(window.URL.revokeObjectURL).toHaveBeenCalledTimes(2);
        });
    });

    describe('AI origin badge', () => {
        const createWrapperWithWidth = async (width, aiOrigin) => {
            jest.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockReturnValue(width);
            const wrapper = await createWrapper({
                props: {
                    source: {
                        id: 'media-id',
                        mimeType: 'image/jpeg',
                        url: 'https://example.com/image.jpg',
                        thumbnails: [],
                        aiOrigin,
                    },
                },
            });
            await flushPromises();

            return wrapper;
        };

        afterEach(() => {
            jest.restoreAllMocks();
        });

        /** @characterization */
        it.each([
            ['ai_generated', 'sw-media.aiOrigin.ai_generated'],
            ['ai_modified', 'sw-media.aiOrigin.ai_modified'],
        ])('shows the label of the AI origin %s in a large preview', async (aiOrigin, label) => {
            const wrapper = await createWrapperWithWidth(180, aiOrigin);

            expect(wrapper.find('.sw-media-preview-v2__ai-origin-badge').text()).toBe(label);
        });

        /** @characterization */
        it('shows only an icon in a small preview', async () => {
            const wrapper = await createWrapperWithWidth(179, 'ai_modified');
            const badge = wrapper.find('.sw-media-preview-v2__ai-origin-badge');

            expect(badge.text()).toBe('');
            expect(badge.classes()).toContain('sw-media-preview-v2__ai-origin-badge--compact');
            expect(badge.attributes('icon')).toBe('sparkles');
        });

        /** @characterization */
        it.each([
            ['a media without AI origin', null, 150],
            ['a preview too small for the badge', 'ai_generated', 99],
        ])('shows no AI origin badge for %s', async (_, aiOrigin, width) => {
            const wrapper = await createWrapperWithWidth(width, aiOrigin);

            expect(wrapper.find('.sw-media-preview-v2__ai-origin-badge').exists()).toBe(false);
        });
    });
});
