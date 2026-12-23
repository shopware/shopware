/**
 * @sw-package discovery
 */
import { mount, type VueWrapper } from '@vue/test-utils';
import fileValidationService from 'src/app/service/file-validation.service';

const wrappers: VueWrapper[] = [];

const noMedia = { get: () => Promise.resolve(null) };

async function createWrapper(source: unknown, props: Record<string, unknown> = {}, mediaRepository = noMedia) {
    const wrapper = mount(await wrapTestComponent('sw-media-preview-v2', { sync: true }), {
        props: { source, ...props },
        global: {
            provide: {
                repositoryFactory: {
                    create: () => mediaRepository,
                },
                fileValidationService: fileValidationService(),
            },
        },
    });
    wrappers.push(wrapper);
    await flushPromises();

    return wrapper;
}

function createMedia(overrides: Record<string, unknown> = {}) {
    return {
        id: 'media-id',
        fileName: 'invoice',
        fileExtension: 'pdf',
        mimeType: 'application/pdf',
        url: 'https://example.com/invoice.pdf',
        thumbnails: [],
        ...overrides,
    };
}

describe('src/app/component/media/sw-media-preview-v2 file icon', () => {
    beforeEach(() => {
        // jsdom does not load media
        jest.spyOn(HTMLMediaElement.prototype, 'load').mockImplementation(() => {});
    });

    afterEach(() => {
        wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
        jest.restoreAllMocks();
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('shows the file icon with the format label for a document', async () => {
        const wrapper = await createWrapper(createMedia());
        const icon = wrapper.find('.sw-media-preview-v2__file-icon .mt-file-icon');

        expect(icon.classes()).toContain('mt-file-icon--format');
        expect(icon.find('.mt-file-icon__format').text()).toBe('PDF');
        expect(icon.attributes('aria-label')).toBe('invoice.pdf');
        expect(wrapper.find('.sw-media-preview-v2__placeholder').exists()).toBe(false);
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0']).each([
        [
            'a preview that is not measured yet',
            0,
            0,
            48,
        ],
        [
            'the 40px box of a list row, with the format label',
            40,
            40,
            40,
        ],
        [
            'a box too small for the format label',
            30,
            30,
            24,
        ],
        [
            'a medium grid tile',
            120,
            100,
            56,
        ],
        [
            'a large grid tile',
            320,
            240,
            96,
        ],
        [
            'a narrow preview, by its width',
            36,
            200,
            40,
        ],
    ])('sizes the icon for %s', async (_description, width, height, size) => {
        jest.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockReturnValue(width);
        jest.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockReturnValue(height);
        jest.spyOn(HTMLElement.prototype, 'clientHeight', 'get').mockReturnValue(height);

        const wrapper = await createWrapper(createMedia());

        expect(wrapper.find('.mt-file-icon').attributes('style')).toContain(`var(--scale-size-${size})`);
    });

    /**
     * The preview has no height of its own in a list row, so the icon got the default size and left its 40px box.
     * @characterization
     */
    it.activeFeatureFlags(['v6.8.0.0'])('sizes the icon for the box around a preview without a height', async () => {
        jest.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockReturnValue(40);
        jest.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockReturnValue(0);
        jest.spyOn(HTMLElement.prototype, 'clientHeight', 'get').mockReturnValue(40);

        const wrapper = await createWrapper(createMedia());

        expect(wrapper.find('.mt-file-icon').attributes('style')).toContain('var(--scale-size-40)');
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('follows the size of the box the preview is positioned in', async () => {
        const observers: { callback: () => void; observe: jest.Mock; disconnect: jest.Mock }[] = [];
        window.ResizeObserver = jest.fn((callback: () => void) => {
            const observer = { callback, observe: jest.fn(), disconnect: jest.fn(), unobserve: jest.fn() };
            observers.push(observer);

            return observer;
        }) as unknown as typeof ResizeObserver;

        try {
            const box = document.createElement('div');
            const offsetParent = jest.spyOn(HTMLElement.prototype, 'offsetParent', 'get').mockReturnValue(box);
            jest.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockReturnValue(40);
            jest.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockReturnValue(0);
            const boxHeight = jest.spyOn(HTMLElement.prototype, 'clientHeight', 'get').mockReturnValue(40);

            const wrapper = await createWrapper(createMedia());

            expect(observers[0].observe).toHaveBeenCalledWith(box);
            expect(wrapper.find('.mt-file-icon').attributes('style')).toContain('var(--scale-size-40)');

            boxHeight.mockReturnValue(24);
            observers[0].callback();
            await flushPromises();

            expect(wrapper.find('.mt-file-icon').attributes('style')).toContain('var(--scale-size-24)');

            wrappers.splice(0).forEach((mounted) => mounted.unmount());

            expect(observers[0].disconnect).toHaveBeenCalledTimes(1);

            // Without a positioned parent only the preview itself is observed
            offsetParent.mockReturnValue(null);
            const unpositioned = await createWrapper(createMedia());

            expect(observers[1].observe).toHaveBeenCalledWith(unpositioned.element);
        } finally {
            delete (window as { ResizeObserver?: unknown }).ResizeObserver;
        }
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'takes the format of stored media from its mime type, and from its extension for a generic one',
        async () => {
            const docx = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
            const detected = await createWrapper(createMedia({ fileName: 'report', fileExtension: 'zip', mimeType: docx }));

            expect(detected.find('.mt-file-icon__format').text()).toBe('DOCX');

            const generic = await createWrapper(
                createMedia({ fileName: 'data', fileExtension: 'csv', mimeType: 'text/plain' }),
            );

            expect(generic.find('.mt-file-icon__format').text()).toBe('CSV');
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('shows the plain page icon for an unknown file type', async () => {
        const wrapper = await createWrapper(
            createMedia({ fileName: 'archive', fileExtension: 'xyz', mimeType: 'application/x-unknown' }),
        );
        const icon = wrapper.find('.mt-file-icon');

        expect(icon.classes()).toContain('mt-file-icon--empty');
        expect(icon.find('.mt-file-icon__format').exists()).toBe(false);
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('shows the broken state for an image the browser could not load', async () => {
        const wrapper = await createWrapper(
            createMedia({
                fileName: 'photo',
                fileExtension: 'jpg',
                mimeType: 'image/jpeg',
                url: 'https://example.com/photo.jpg',
            }),
        );

        expect(wrapper.find('.mt-file-icon').exists()).toBe(false);

        await wrapper.find('img.sw-media-preview-v2__item').trigger('error');

        expect(wrapper.find('img').exists()).toBe(false);
        expect(wrapper.find('.mt-file-icon').classes()).toContain('mt-file-icon--broken');
        expect(wrapper.find('.mt-file-icon').attributes('aria-label')).toBe(
            'sw-media.sidebar.infoMissingFile.titleMissingFile',
        );
        expect(wrapper.find('.sw-media-preview-v2__warning-icon').exists()).toBe(true);
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('shows the broken state for media without a file', async () => {
        const wrapper = await createWrapper(createMedia({ fileName: null, fileExtension: null, mimeType: null, url: null }));

        expect(wrapper.find('.mt-file-icon').classes()).toContain('mt-file-icon--broken');
        expect(wrapper.find('.mt-file-icon').attributes('aria-label')).toBe(
            'sw-media.sidebar.infoMissingFile.titleMissingFile',
        );
        expect(wrapper.find('.sw-media-preview-v2__warning-icon').exists()).toBe(true);
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'shows a video the browser does not play as a file icon with a warning',
        async () => {
            const wrapper = await createWrapper(
                createMedia({
                    fileName: 'clip',
                    fileExtension: 'mov',
                    mimeType: 'video/quicktime',
                    url: 'https://example.com/clip.mov',
                }),
            );

            expect(wrapper.find('video').exists()).toBe(false);
            expect(wrapper.find('.mt-file-icon__format').text()).toBe('MOV');
            expect(wrapper.find('.sw-media-preview-v2__warning-icon').exists()).toBe(true);
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'previews a playable video and falls back to the broken icon when it fails',
        async () => {
            const wrapper = await createWrapper(
                createMedia({
                    fileName: 'clip',
                    fileExtension: 'mp4',
                    mimeType: 'video/mp4',
                    url: 'https://example.com/clip.mp4',
                }),
            );

            expect(wrapper.find('video').exists()).toBe(true);
            expect(wrapper.find('.mt-file-icon').exists()).toBe(false);

            await wrapper.find('video source').trigger('error');

            expect(wrapper.find('video').exists()).toBe(false);
            expect(wrapper.find('.sw-media-preview-v2__play-button').exists()).toBe(false);
            expect(wrapper.find('.mt-file-icon').classes()).toContain('mt-file-icon--broken');
            expect(wrapper.find('.mt-file-icon').attributes('aria-label')).toBe(
                'sw-media.sidebar.infoMissingFile.titleMissingFile',
            );
            expect(wrapper.find('.sw-media-preview-v2__warning-icon').exists()).toBe(true);
            expect(wrapper.emitted('media-preview-load-error')).toHaveLength(1);
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'falls back to the broken icon for a video the browser loads but cannot decode',
        async () => {
            const wrapper = await createWrapper(
                createMedia({
                    fileName: 'clip',
                    fileExtension: 'mp4',
                    mimeType: 'video/mp4',
                    url: 'https://example.com/clip.mp4',
                }),
            );

            await wrapper.find('video').trigger('error');

            expect(wrapper.find('video').exists()).toBe(false);
            expect(wrapper.find('.mt-file-icon').classes()).toContain('mt-file-icon--broken');
            expect(wrapper.emitted('media-preview-load-error')).toHaveLength(1);
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('shows a private video as a file icon without a play button', async () => {
        const wrapper = await createWrapper(
            createMedia({
                fileName: 'clip',
                fileExtension: 'mp4',
                mimeType: 'video/mp4',
                url: 'https://example.com/clip.mp4',
            }),
            { mediaIsPrivate: true },
        );

        expect(wrapper.find('video').exists()).toBe(false);
        expect(wrapper.find('.sw-media-preview-v2__play-button').exists()).toBe(false);
        expect(wrapper.find('.mt-file-icon__format').text()).toBe('MP4');
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('shows the file icon above the player of an audio file', async () => {
        const wrapper = await createWrapper(
            createMedia({
                fileName: 'song',
                fileExtension: 'mp3',
                mimeType: 'audio/mpeg',
                url: 'https://example.com/song.mp3',
            }),
        );

        expect(wrapper.find('audio').exists()).toBe(true);
        expect(wrapper.find('.sw-media-preview-v2__file-icon').classes()).toContain('is--above-player');
        expect(wrapper.find('.mt-file-icon__format').text()).toBe('MP3');
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'derives the icon of a URL from its file name, without query and fragment',
        async () => {
            const wrapper = await createWrapper(new URL('https://example.com/files/manual.pdf?download=1#page=2'));

            await wrapper.find('img').trigger('error');

            const icon = wrapper.find('.mt-file-icon');
            expect(icon.find('.mt-file-icon__format').text()).toBe('PDF');
            expect(icon.attributes('aria-label')).toBe('manual.pdf');
            expect(icon.classes()).not.toContain('mt-file-icon--broken');
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('labels the icon of a picked file without a name with its mime type', async () => {
        const wrapper = await createWrapper(new File(['pdf'], '', { type: 'application/pdf' }));

        expect(wrapper.find('.mt-file-icon').attributes('aria-label')).toBe('application/pdf');
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('shows the broken state for a path the browser could not load', async () => {
        // A path is no media id, so the repository rejects it and the preview loads the path itself
        const wrapper = await createWrapper(
            '/bundles/administration/static/img/missing.webp',
            {},
            {
                get: () => Promise.reject(new Error('not found')),
            },
        );

        await wrapper.find('img').trigger('error');

        expect(wrapper.find('.mt-file-icon').classes()).toContain('mt-file-icon--broken');
        expect(wrapper.find('.mt-file-icon').attributes('aria-label')).toBe(
            'sw-media.sidebar.infoMissingFile.titleMissingFile',
        );
        expect(wrapper.find('.sw-media-preview-v2__warning-icon').exists()).toBe(true);
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('renders the file icon without the file validation service', async () => {
        const wrapper = mount(await wrapTestComponent('sw-media-preview-v2', { sync: true }), {
            props: { source: createMedia({ fileName: 'data', fileExtension: 'csv', mimeType: 'text/csv' }) },
            global: {
                provide: {
                    repositoryFactory: { create: () => noMedia },
                },
            },
        });
        wrappers.push(wrapper);
        await flushPromises();

        expect(wrapper.find('.mt-file-icon__format').text()).toBe('CSV');
    });

    /** @characterization */
    it.deprecated('v6.8.0.0')('keeps the placeholder image without the major flag', async () => {
        const wrapper = await createWrapper(createMedia());

        expect(wrapper.find('.mt-file-icon').exists()).toBe(false);
        expect(wrapper.find('img.sw-media-preview-v2__placeholder').attributes('src')).toContain(
            'icons-multicolor-file-thumbnail-pdf.svg',
        );
    });

    /** @characterization */
    it.deprecated('v6.8.0.0')(
        'keeps the video element of a video the browser could not load without the major flag',
        async () => {
            const wrapper = await createWrapper(
                createMedia({
                    fileName: 'clip',
                    fileExtension: 'mp4',
                    mimeType: 'video/mp4',
                    url: 'https://example.com/clip.mp4',
                }),
            );

            await wrapper.find('video source').trigger('error');

            expect(wrapper.find('video').exists()).toBe(true);
            expect(wrapper.find('.sw-media-preview-v2__play-button').exists()).toBe(true);
        },
    );
});
