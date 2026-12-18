/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import FileValidationService from 'src/app/service/file-validation.service';

async function createWrapper(props = {}) {
    const wrapper = mount(await wrapTestComponent('sw-media-upload-v2', { sync: true }), {
        props: {
            uploadTag: 'my-upload',
            allowMultiSelect: false,
            ...props,
        },
        global: {
            renderStubDefaultSlot: true,
            directives: {
                droppable: {},
            },
            stubs: {
                'sw-media-preview-v2': await wrapTestComponent('sw-media-preview-v2', { sync: true }),
                'sw-context-button': true,
                'sw-context-menu-item': true,
                'sw-media-url-form': true,
            },
            provide: {
                fileValidationService: new FileValidationService(),
                mediaPresignedUploadService: {},
                repositoryFactory: {
                    create: () => ({
                        get: () => Promise.resolve(null),
                    }),
                },
                mediaService: {
                    addListener: () => {},
                    removeByTag: () => {},
                    removeListener: () => {},
                },
            },
        },
    });
    await flushPromises();

    return wrapper;
}

const storedVideo = {
    id: 'video-id',
    fileName: 'trailer',
    fileExtension: 'mp4',
    mimeType: 'video/mp4',
    url: 'https://example.com/media/trailer.mp4',
};

describe('src/app/component/media/sw-media-upload-v2 video in the single file preview', () => {
    let originalMediaLoad;

    beforeAll(() => {
        originalMediaLoad = HTMLMediaElement.prototype.load;
        HTMLMediaElement.prototype.load = jest.fn();
    });

    beforeEach(() => {
        window.URL.createObjectURL = jest.fn((file) => `blob:${file.name}`);
        window.URL.revokeObjectURL = jest.fn();
    });

    afterAll(() => {
        HTMLMediaElement.prototype.load = originalMediaLoad;
    });

    it('should show the first frame of a selected video instead of the file icon', async () => {
        const wrapper = await createWrapper({ source: storedVideo });

        const video = wrapper.find('.sw-media-upload-v2__preview video');

        expect(video.find('source').attributes('src')).toBe(storedVideo.url);
        expect(video.attributes('poster')).toBeUndefined();
        expect(video.attributes('preload')).toBe('metadata');
        expect(wrapper.find('.sw-media-upload-v2__preview.is--file-icon').exists()).toBe(false);
    });

    it('should show the cover of a selected video that has one', async () => {
        const wrapper = await createWrapper({
            source: {
                ...storedVideo,
                extensions: { videoCoverMedia: { url: 'https://example.com/media/cover.jpg' } },
            },
        });

        expect(wrapper.find('.sw-media-upload-v2__preview video').attributes('poster')).toBe(
            'https://example.com/media/cover.jpg',
        );
    });

    it('should show the first frame of a video picked from disk', async () => {
        const wrapper = await createWrapper({ useFileData: true, fileAccept: 'video/*' });

        const fileInput = wrapper.find('.sw-media-upload-v2__file-input');
        Object.defineProperty(fileInput.element, 'files', {
            get: () => [new File(['video'], 'trailer.mp4', { type: 'video/mp4' })],
        });
        await fileInput.trigger('change');
        await flushPromises();

        expect(wrapper.find('.sw-media-upload-v2__preview video source').attributes('src')).toBe('blob:trailer.mp4');
        expect(wrapper.find('.sw-media-upload-v2__preview.is--file-icon').exists()).toBe(false);
    });

    it('should not offer a play button, as the video cannot be played in the upload box', async () => {
        const wrapper = await createWrapper({ source: storedVideo });

        expect(wrapper.find('.sw-media-upload-v2__preview video').exists()).toBe(true);
        expect(wrapper.find('.sw-media-preview-v2__play-button').exists()).toBe(false);
    });

    it('should fall back to the file icon when the browser cannot load the video', async () => {
        const wrapper = await createWrapper({ source: storedVideo });

        await wrapper.find('.sw-media-upload-v2__preview video source').trigger('error');

        const preview = wrapper.find('.sw-media-upload-v2__preview.is--file-icon');

        expect(preview.find('.mt-file-icon__format').text()).toBe('MP4');
        expect(wrapper.find('video').exists()).toBe(false);
    });

    it('should try the preview again for another video after one could not be loaded', async () => {
        const wrapper = await createWrapper({ source: storedVideo });

        await wrapper.find('.sw-media-upload-v2__preview video source').trigger('error');
        await wrapper.setProps({
            source: { ...storedVideo, id: 'other-video-id', url: 'https://example.com/media/other.mp4' },
        });
        await flushPromises();

        expect(wrapper.find('.sw-media-upload-v2__preview video source').attributes('src')).toBe(
            'https://example.com/media/other.mp4',
        );
    });

    it.each([
        [
            'a video format the browser does not play',
            { ...storedVideo, fileExtension: 'mov', mimeType: 'video/quicktime' },
            'MOV',
        ],
        ['an audio file', { ...storedVideo, fileExtension: 'mp3', mimeType: 'audio/mpeg' }, 'MP3'],
        ['a video url, which is not stored yet', new URL('https://example.com/trailer.mp4'), 'MP4'],
    ])('should show the file icon for %s', async (_description, source, format) => {
        const wrapper = await createWrapper({ source });

        const preview = wrapper.find('.sw-media-upload-v2__preview.is--file-icon');

        expect(preview.find('.mt-file-icon__format').text()).toBe(format);
        expect(wrapper.find('video').exists()).toBe(false);
    });
});
