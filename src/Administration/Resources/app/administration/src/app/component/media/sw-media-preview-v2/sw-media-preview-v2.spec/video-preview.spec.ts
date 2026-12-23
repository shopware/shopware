/**
 * @sw-package discovery
 */
import { mount, type VueWrapper } from '@vue/test-utils';

const wrappers: VueWrapper[] = [];

async function createWrapper(source: unknown) {
    const wrapper = mount(await wrapTestComponent('sw-media-preview-v2', { sync: true }), {
        props: { source },
        global: {
            provide: {
                repositoryFactory: {
                    create: () => ({
                        get: () => Promise.resolve(null),
                    }),
                },
            },
        },
    });
    wrappers.push(wrapper);
    await flushPromises();

    return wrapper;
}

// The preview is a JavaScript component, so its props are unknown to the typed wrapper.
async function setProps(wrapper: VueWrapper, props: Record<string, unknown>): Promise<void> {
    await (wrapper as unknown as { setProps: (props: Record<string, unknown>) => Promise<void> }).setProps(props);
}

const createObjectURL = jest.fn<string, [Blob | MediaSource]>();
const revokeObjectURL = jest.fn<void, [string]>();

describe('src/app/component/media/sw-media-preview-v2 video preview', () => {
    beforeEach(() => {
        // jsdom implements neither loading media nor object URLs
        jest.spyOn(HTMLMediaElement.prototype, 'load').mockImplementation(() => {});
        createObjectURL.mockImplementation((file: Blob | MediaSource) => `blob:${(file as File).name}`);
        window.URL.createObjectURL = createObjectURL;
        window.URL.revokeObjectURL = revokeObjectURL;
    });

    afterEach(() => {
        wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
        jest.restoreAllMocks();
        createObjectURL.mockReset();
        revokeObjectURL.mockReset();
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0']).each([
        ['video', 'video/mp4'],
        ['audio', 'audio/mpeg'],
    ])('shows no play button on a %s preview, as the preview cannot play without controls', async (_group, mimeType) => {
        const wrapper = await createWrapper({ mimeType, url: 'media-url' });

        expect(wrapper.find('.sw-media-preview-v2__play-button').exists()).toBe(false);
    });

    /** @characterization */
    it.deprecated('v6.8.0.0').each([
        ['video', 'video/mp4'],
        ['audio', 'audio/mpeg'],
    ])('shows the play button of a %s preview by default and hides it on request', async (_group, mimeType) => {
        const wrapper = await createWrapper({ mimeType, url: 'media-url' });

        expect(wrapper.find('.sw-media-preview-v2__play-button').exists()).toBe(true);

        await setProps(wrapper, { hidePlayButton: true });

        expect(wrapper.find('.sw-media-preview-v2__play-button').exists()).toBe(false);
    });

    /** @characterization */
    it('reports a video the browser could not load', async () => {
        const source = { mimeType: 'video/mp4', url: 'broken-video-url' };
        const wrapper = await createWrapper(source);

        await wrapper.find('video source').trigger('error');

        expect(wrapper.emitted('media-preview-load-error')).toStrictEqual([[{ item: source }]]);
    });

    /** @characterization */
    it('plays a picked video file from an object url, created once and released with the preview', async () => {
        const wrapper = await createWrapper(new File(['video'], 'trailer.mp4', { type: 'video/mp4' }));

        expect(wrapper.find('video source').attributes('src')).toBe('blob:trailer.mp4');

        await setProps(wrapper, { hidePlayButton: true });

        expect(createObjectURL).toHaveBeenCalledTimes(1);

        wrapper.unmount();

        expect(revokeObjectURL).toHaveBeenCalledWith('blob:trailer.mp4');
    });

    /** @characterization */
    it('still reads a picked image file as a data url, without an object url', async () => {
        jest.spyOn(Shopware.Utils.fileReader, 'readAsDataURL').mockResolvedValue('data:image/png;base64,aW1hZ2U=');

        const wrapper = await createWrapper(new File(['image'], 'photo.png', { type: 'image/png' }));

        expect(wrapper.find('img.sw-media-preview-v2__item').attributes('src')).toBe('data:image/png;base64,aW1hZ2U=');
        expect(createObjectURL).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('keeps the object url of a video file that is shown again', async () => {
        const video = new File(['video'], 'trailer.mp4', { type: 'video/mp4' });
        const wrapper = await createWrapper(video);

        await setProps(wrapper, { source: { mimeType: 'video/mp4', url: 'media-url' } });
        await flushPromises();
        await setProps(wrapper, { source: video });
        await flushPromises();

        expect(wrapper.find('video source').attributes('src')).toBe('blob:trailer.mp4');
        expect(createObjectURL).toHaveBeenCalledTimes(1);
    });

    /** @characterization */
    it('releases the object url of a video file that is replaced', async () => {
        const wrapper = await createWrapper(new File(['video'], 'first.mp4', { type: 'video/mp4' }));

        await setProps(wrapper, { source: new File(['video'], 'second.mp4', { type: 'video/mp4' }) });
        await flushPromises();

        expect(wrapper.find('video source').attributes('src')).toBe('blob:second.mp4');
        expect(revokeObjectURL).toHaveBeenCalledWith('blob:first.mp4');
    });
});
