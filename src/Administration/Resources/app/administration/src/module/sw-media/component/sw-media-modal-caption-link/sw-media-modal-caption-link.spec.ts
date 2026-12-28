/**
 * @sw-package discovery
 */
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import type { ComponentPublicInstance } from 'vue';
import {
    convertSubRipFiles,
    findVideosNamedLike,
    saveVideoCaptions,
    searchVideos,
} from 'src/app/service/video-caption.service';

type StubComponent = ComponentPublicInstance<Record<string, unknown>>;

const notifySuccess = jest.fn();
const notifyError = jest.fn();

jest.mock('src/app/composables/use-notification', () => ({
    __esModule: true,
    default: () => ({ createNotificationSuccess: notifySuccess, createNotificationError: notifyError }),
}));

jest.mock('src/app/service/video-caption.service', () => ({
    ...jest.requireActual<Record<string, unknown>>('src/app/service/video-caption.service'),
    saveVideoCaptions: jest.fn(() => Promise.resolve()),
    convertSubRipFiles: jest.fn(),
    searchVideos: jest.fn(),
    findVideosNamedLike: jest.fn(),
    loadFolderPaths: jest.fn(() => Promise.resolve(new Map<string | null, string>([[null, 'Media']]))),
}));

const videos = [
    { id: 'coffee', fileName: 'camp-coffee-how-to', fileExtension: 'mp4', mediaFolderId: null, metaData: null },
    {
        id: 'tent',
        fileName: 'tent-setup-guide',
        fileExtension: 'mp4',
        mediaFolderId: null,
        url: 'https://shop.test/media/tent-setup-guide.mp4',
        metaData: { video: { captions: [{ mediaId: 'en-file', language: 'en', label: null, default: true }] } },
    },
];

const search = jest.fn();

function translate(key: string, values?: Record<string, unknown>): string {
    return values ? `${key} ${JSON.stringify(values)}` : key;
}

async function createWrapper(fileName: string, fileExtension = 'vtt') {
    const wrapper = mount(await wrapTestComponent('sw-media-modal-caption-link', { sync: true }), {
        props: { captionFile: { id: 'caption-file', fileName, fileExtension } as never },
        global: {
            mocks: { $t: translate },
            provide: { repositoryFactory: { create: () => ({ search }) } },
            stubs: {
                'sw-modal': {
                    props: ['title'],
                    template: '<section><h2>{{ title }}</h2><slot /><footer><slot name="modal-footer" /></footer></section>',
                },
                'sw-simple-search-field': {
                    props: ['value'],
                    emits: ['search-term-change'],
                    template: '<input class="search" :value="value" />',
                },
                'mt-icon': true,
                'mt-button': {
                    props: ['disabled'],
                    emits: ['click'],
                    template: '<button :disabled="disabled" @click="$emit(\'click\')"><slot /></button>',
                },
                'sw-confirm-modal': {
                    props: ['title', 'text'],
                    emits: ['confirm', 'cancel', 'close'],
                    template:
                        '<div class="convert-confirm"><p>{{ text }}</p><button class="convert-yes" @click="$emit(\'confirm\')" /><button class="convert-no" @click="$emit(\'cancel\')" /></div>',
                },
                'mt-select': {
                    props: ['modelValue', 'options'],
                    emits: ['update:modelValue'],
                    template: '<div class="language-select" />',
                },
            },
        },
    });

    await flushPromises();

    return wrapper;
}

function videoNames(wrapper: VueWrapper): string[] {
    return wrapper.findAll('.sw-media-modal-caption-link__name').map((name) => name.text());
}

async function pickVideo(wrapper: VueWrapper, name: string): Promise<void> {
    const video = wrapper.findAll('.sw-media-modal-caption-link__video').find((entry) => entry.text().includes(name));

    if (!video) {
        throw new Error(`Video not found: ${name}`);
    }

    await video.trigger('click');
}

describe('module/sw-media/component/sw-media-modal-caption-link', () => {
    beforeEach(() => {
        jest.clearAllMocks();
        search.mockReset();
        search.mockResolvedValue([]);
        jest.mocked(searchVideos).mockImplementation((term: string) => {
            const items = videos.filter((video) => video.fileName.includes(term));

            return Promise.resolve({ items, hasMore: false } as never);
        });
        jest.mocked(findVideosNamedLike).mockResolvedValue([videos[1]] as never);
        Shopware.Store.get('session').currentLocale = 'en-GB';
    });

    /** @characterization */
    it('should list the video the caption file is named after first', async () => {
        const wrapper = await createWrapper('tent-setup-guide.de');

        expect(videoNames(wrapper)).toEqual(['tent-setup-guide.mp4', 'camp-coffee-how-to.mp4']);
        expect(wrapper.find('.language-select').exists()).toBe(false);
        expect(wrapper.find('.sw-media-modal-caption-link__confirm').attributes('disabled')).toBeDefined();
    });

    /** @characterization */
    it('should load the cover images of all videos with one search and show them as thumbnails', async () => {
        const tent = { ...videos[1], metaData: { video: { coverMediaId: 'tent-cover' } } };

        jest.mocked(findVideosNamedLike).mockResolvedValue([tent] as never);
        jest.mocked(searchVideos).mockResolvedValue({
            items: [{ ...videos[0], metaData: { video: { coverMediaId: 'coffee-cover' } } }, tent],
            hasMore: false,
        } as never);
        search.mockResolvedValueOnce([
            { id: 'coffee-cover', url: 'https://shop.test/media/coffee.jpg', thumbnails: [] },
            {
                id: 'tent-cover',
                url: 'https://shop.test/media/tent.jpg',
                thumbnails: [
                    { width: 400, url: 'https://shop.test/thumbnail/tent_400.jpg' },
                    { width: 40, url: 'https://shop.test/thumbnail/tent_40.jpg' },
                    { width: 200, url: 'https://shop.test/thumbnail/tent_200.jpg' },
                ],
            },
        ]);

        const wrapper = await createWrapper('tent-setup-guide.de');
        const images = wrapper.findAll('.sw-media-modal-caption-link__thumbnail-image');

        expect(search).toHaveBeenCalledTimes(1);
        // The smallest thumbnail that still covers the tile, or the cover itself without thumbnails
        expect(images.map((image) => image.attributes('src'))).toEqual([
            'https://shop.test/thumbnail/tent_200.jpg',
            'https://shop.test/media/coffee.jpg',
        ]);
        expect(wrapper.find('.sw-media-modal-caption-link__thumbnail-video').exists()).toBe(false);
    });

    /** @characterization */
    it('should show the first frame of a video without a cover as its thumbnail', async () => {
        const wrapper = await createWrapper('tent-setup-guide.de');
        const thumbnails = wrapper.findAll('.sw-media-modal-caption-link__thumbnail-video');

        expect(thumbnails).toHaveLength(1);
        expect(thumbnails[0].attributes('src')).toBe('https://shop.test/media/tent-setup-guide.mp4#t=0.001');
        expect(thumbnails[0].attributes('preload')).toBe('metadata');
    });

    /**
     * The videos are searched and paged on the server instead of loading a fixed number of them.
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23622#discussion_r4785250008
     */
    it('should load the next page of videos on demand', async () => {
        jest.mocked(searchVideos).mockResolvedValueOnce({ items: [videos[1]], hasMore: true } as never);

        const wrapper = await createWrapper('tent-setup-guide.de');

        expect(videoNames(wrapper)).toEqual(['tent-setup-guide.mp4']);

        jest.mocked(searchVideos).mockResolvedValueOnce({ items: [videos[0]], hasMore: false } as never);

        await wrapper.find('.sw-media-modal-caption-link__load-more').trigger('click');
        await flushPromises();

        expect(searchVideos).toHaveBeenLastCalledWith('', 2);
        expect(videoNames(wrapper)).toEqual(['tent-setup-guide.mp4', 'camp-coffee-how-to.mp4']);
        expect(wrapper.find('.sw-media-modal-caption-link__load-more').exists()).toBe(false);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23622#discussion_r4785250008
     */
    it('should search the videos on the server by the search term', async () => {
        const wrapper = await createWrapper('tent-setup-guide.de');

        wrapper.getComponent<StubComponent>('.search').vm.$emit('search-term-change', 'coffee');
        await flushPromises();

        expect(searchVideos).toHaveBeenLastCalledWith('coffee', 1);
        expect(videoNames(wrapper)).toEqual(['camp-coffee-how-to.mp4']);

        wrapper.getComponent<StubComponent>('.search').vm.$emit('search-term-change', 'unknown');
        await flushPromises();

        expect(wrapper.find('.sw-media-modal-caption-link__empty').text()).toBe('sw-media.captions.linkModal.empty');
    });

    /** @characterization */
    it('should link the file with the language guessed from its name', async () => {
        const wrapper = await createWrapper('tent-setup-guide.de');

        await pickVideo(wrapper, 'tent-setup-guide.mp4');

        expect(wrapper.getComponent<StubComponent>('.language-select').props('modelValue')).toBe('de');

        await wrapper.find('.sw-media-modal-caption-link__confirm').trigger('click');
        await flushPromises();

        expect(saveVideoCaptions).toHaveBeenCalledWith('tent', [
            { mediaId: 'en-file', language: 'en', label: null, default: true },
            { mediaId: 'caption-file', language: 'de', label: null, default: false },
        ]);
        expect(notifySuccess).toHaveBeenCalledWith({
            message: 'sw-media.captions.notificationLinked {"language":"German","video":"tent-setup-guide.mp4"}',
        });
        expect(wrapper.emitted('caption-linked')).toEqual([['caption-file']]);
    });

    /** @characterization */
    it('should not offer a language the picked video already has', async () => {
        const wrapper = await createWrapper('tent-setup-guide.en');

        await pickVideo(wrapper, 'tent-setup-guide.mp4');

        const select = wrapper.getComponent<StubComponent>('.language-select');

        expect(select.props('modelValue')).toBeNull();
        expect((select.props('options') as { value: string }[]).some((option) => option.value === 'en')).toBe(false);
        expect(wrapper.find('.sw-media-modal-caption-link__confirm').attributes('disabled')).toBeDefined();
    });

    /**
     * A default caption switches captions on when the video starts, which is the decision of the merchant.
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23622#discussion_r4786175850
     */
    it('should not make the file the default of a video without captions', async () => {
        const wrapper = await createWrapper('captions-final-v2');

        await pickVideo(wrapper, 'camp-coffee-how-to.mp4');
        wrapper.getComponent<StubComponent>('.language-select').vm.$emit('update:modelValue', 'en');
        await flushPromises();

        await wrapper.find('.sw-media-modal-caption-link__confirm').trigger('click');
        await flushPromises();

        expect(saveVideoCaptions).toHaveBeenCalledWith('coffee', [
            { mediaId: 'caption-file', language: 'en', label: null, default: false },
        ]);
    });

    describe('SubRip file', () => {
        async function createWrapperReadyToLink() {
            const wrapper = await createWrapper('tent-setup-guide.de', 'srt');

            await pickVideo(wrapper, 'tent-setup-guide.mp4');
            await wrapper.find('.sw-media-modal-caption-link__confirm').trigger('click');
            await flushPromises();

            return wrapper;
        }

        /** @characterization */
        it('should ask before the SubRip file is converted', async () => {
            const wrapper = await createWrapperReadyToLink();

            expect(wrapper.find('.convert-confirm').text()).toBe(
                'sw-media.captions.convert.text {"names":"tent-setup-guide.de.srt"}',
            );
            expect(saveVideoCaptions).not.toHaveBeenCalled();
        });

        /** @characterization */
        it('should link the WebVTT copy after the merchant agreed', async () => {
            jest.mocked(convertSubRipFiles).mockResolvedValue(new Map([['caption-file', 'converted-file']]));

            const wrapper = await createWrapperReadyToLink();

            await wrapper.find('.convert-yes').trigger('click');
            await flushPromises();

            expect(convertSubRipFiles).toHaveBeenCalledWith(['caption-file']);
            expect(saveVideoCaptions).toHaveBeenCalledWith('tent', [
                { mediaId: 'en-file', language: 'en', label: null, default: true },
                { mediaId: 'converted-file', language: 'de', label: null, default: false },
            ]);
            expect(wrapper.emitted('caption-linked')).toEqual([['converted-file']]);
        });

        /** @characterization */
        it('should link nothing when the merchant declines', async () => {
            const wrapper = await createWrapperReadyToLink();

            await wrapper.find('.convert-no').trigger('click');
            await flushPromises();

            expect(wrapper.find('.convert-confirm').exists()).toBe(false);
            expect(convertSubRipFiles).not.toHaveBeenCalled();
            expect(saveVideoCaptions).not.toHaveBeenCalled();
            expect(wrapper.emitted('caption-linked')).toBeUndefined();
        });

        /** @characterization */
        it('should report a failed conversion and link nothing', async () => {
            jest.mocked(convertSubRipFiles).mockRejectedValue(new Error('failed'));

            const wrapper = await createWrapperReadyToLink();

            await wrapper.find('.convert-yes').trigger('click');
            await flushPromises();

            expect(notifyError).toHaveBeenCalledWith({ message: 'sw-media.captions.convert.error' });
            expect(saveVideoCaptions).not.toHaveBeenCalled();
        });
    });

    /** @characterization */
    it('should keep the modal open and report when linking fails', async () => {
        jest.mocked(saveVideoCaptions).mockRejectedValueOnce(new Error('failed'));

        const wrapper = await createWrapper('tent-setup-guide.de');

        await pickVideo(wrapper, 'tent-setup-guide.mp4');
        await wrapper.find('.sw-media-modal-caption-link__confirm').trigger('click');
        await flushPromises();

        expect(notifyError).toHaveBeenCalledWith({ message: 'sw-media.captions.notificationSaveError' });
        expect(wrapper.emitted('caption-linked')).toBeUndefined();
    });
});
