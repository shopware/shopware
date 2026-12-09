/**
 * @sw-package discovery
 */
import { flushPromises, mount } from '@vue/test-utils';

const getVideoCaptionFile = jest.fn<Promise<unknown>, [string]>();

function translate(key: string, values?: Record<string, unknown>): string {
    return values ? `${key} ${JSON.stringify(values)}` : key;
}

async function createWrapper() {
    const wrapper = mount(await wrapTestComponent('sw-media-caption-preview', { sync: true }), {
        props: { mediaId: 'english-file' },
        global: {
            mocks: { $t: translate },
            provide: { mediaService: { getVideoCaptionFile } },
            stubs: { 'mt-loader': true },
        },
    });

    await flushPromises();

    return wrapper;
}

describe('module/sw-media/component/sw-media-caption-preview', () => {
    beforeEach(() => {
        getVideoCaptionFile.mockReset();
    });

    /** @characterization */
    it('should show the captions of the file with their start time', async () => {
        getVideoCaptionFile.mockResolvedValue(
            'WEBVTT\n\n00:00:00.500 --> 00:00:03.500\nPitch the tent.\n\n00:01:05.000 --> 00:01:09.900\nDone.\n',
        );

        const wrapper = await createWrapper();

        expect(getVideoCaptionFile).toHaveBeenCalledWith('english-file');
        expect(wrapper.find('.sw-media-caption-preview__summary').text()).toBe(
            'sw-media.captions.preview.summary {"count":2,"time":"1:09"}',
        );
        expect(wrapper.findAll('.sw-media-caption-preview__cue').map((cue) => cue.text())).toEqual([
            '0:00 Pitch the tent.',
            '1:05 Done.',
        ]);
    });

    /** @characterization */
    it('should say when the file has no captions', async () => {
        getVideoCaptionFile.mockResolvedValue('WEBVTT\n');

        const wrapper = await createWrapper();

        expect(wrapper.find('.sw-media-caption-preview__empty').text()).toBe('sw-media.captions.preview.empty');
    });

    /** @characterization */
    it('should say when the file cannot be read', async () => {
        getVideoCaptionFile.mockRejectedValue(new Error('Not Found'));

        const wrapper = await createWrapper();

        expect(wrapper.find('.sw-media-caption-preview__empty').text()).toBe('sw-media.captions.preview.unreadable');
    });

    /** @characterization */
    it('should load the captions of another file when the media changes', async () => {
        getVideoCaptionFile.mockResolvedValue('WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nFirst file\n');

        const wrapper = await createWrapper();

        getVideoCaptionFile.mockResolvedValue('WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nSecond file\n');
        await wrapper.setProps({ mediaId: 'german-file' } as never);
        await flushPromises();

        expect(getVideoCaptionFile).toHaveBeenLastCalledWith('german-file');
        expect(wrapper.find('.sw-media-caption-preview__text').text()).toBe('Second file');
    });
});
