/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';

async function createWrapper(source) {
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
    await flushPromises();

    return wrapper;
}

describe('src/app/component/media/sw-media-preview-v2 video preview', () => {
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

    it.each([
        ['video', 'video/mp4'],
        ['audio', 'audio/mpeg'],
    ])('shows the play button of a %s preview by default and hides it on request', async (_group, mimeType) => {
        const wrapper = await createWrapper({ mimeType, url: 'media-url' });

        expect(wrapper.find('.sw-media-preview-v2__play-button').exists()).toBe(true);

        await wrapper.setProps({ hidePlayButton: true });

        expect(wrapper.find('.sw-media-preview-v2__play-button').exists()).toBe(false);
    });

    it('reports a video the browser could not load', async () => {
        const source = { mimeType: 'video/mp4', url: 'broken-video-url' };
        const wrapper = await createWrapper(source);

        await wrapper.find('video source').trigger('error');

        expect(wrapper.emitted('media-preview-load-error')).toStrictEqual([[{ item: source }]]);
    });

    it('plays a picked video file from an object url, created once and released with the preview', async () => {
        const wrapper = await createWrapper(new File(['video'], 'trailer.mp4', { type: 'video/mp4' }));

        expect(wrapper.find('video source').attributes('src')).toBe('blob:trailer.mp4');

        await wrapper.setProps({ hidePlayButton: true });

        expect(window.URL.createObjectURL).toHaveBeenCalledTimes(1);

        wrapper.unmount();

        expect(window.URL.revokeObjectURL).toHaveBeenCalledWith('blob:trailer.mp4');
    });

    it('releases the object url of a video file that is replaced', async () => {
        const wrapper = await createWrapper(new File(['video'], 'first.mp4', { type: 'video/mp4' }));

        await wrapper.setProps({ source: new File(['video'], 'second.mp4', { type: 'video/mp4' }) });
        await flushPromises();

        expect(wrapper.find('video source').attributes('src')).toBe('blob:second.mp4');
        expect(window.URL.revokeObjectURL).toHaveBeenCalledWith('blob:first.mp4');
    });
});
