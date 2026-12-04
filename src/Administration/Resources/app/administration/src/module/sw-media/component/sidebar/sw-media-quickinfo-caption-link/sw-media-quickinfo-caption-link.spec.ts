/**
 * @sw-package discovery
 */
import { flushPromises, mount } from '@vue/test-utils';
import type { ComponentPublicInstance } from 'vue';
import { findLinkedVideo, saveVideoCaptions } from 'src/app/service/video-caption.service';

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
    findLinkedVideo: jest.fn(() => Promise.resolve(null)),
}));

const french = { mediaId: 'fr-file', language: 'fr', label: null, default: true };
const german = { mediaId: 'de-file', language: 'de', label: null, default: false };
const linked = {
    video: {
        id: 'video',
        fileName: 'tent-setup-guide',
        fileExtension: 'mp4',
        mediaFolderId: 'videos',
        url: 'https://shop.test/media/tent-setup-guide.mp4',
        metaData: { video: { captions: [french, german] } },
    },
    caption: french,
};

function translate(key: string, values?: Record<string, unknown>): string {
    return values ? `${key} ${JSON.stringify(values)}` : key;
}

async function createWrapper({
    canEdit = true,
    privileges = ['media.editor', 'media.creator'],
    fileExtension = 'vtt',
} = {}) {
    const wrapper = mount(await wrapTestComponent('sw-media-quickinfo-caption-link', { sync: true }), {
        props: { item: { id: 'fr-file', fileName: 'tent-setup-guide.fr', fileExtension } as never, editable: true },
        global: {
            mocks: { $t: translate },
            directives: { tooltip: {} },
            provide: { acl: { can: (privilege: string) => canEdit && privileges.includes(privilege) } },
            stubs: {
                'sw-media-collapse': { template: '<section><slot name="content" /></section>' },
                'router-link': { props: ['to'], template: '<a class="router-link"><slot /></a>' },
                'mt-icon': true,
                'mt-button': {
                    props: ['disabled'],
                    emits: ['click'],
                    template: '<button :disabled="disabled" @click="$emit(\'click\')"><slot /></button>',
                },
                'sw-media-modal-caption-link': {
                    props: ['captionFile'],
                    emits: ['caption-linked', 'modal-close'],
                    template: '<div class="link-modal" />',
                },
            },
        },
    });

    await flushPromises();

    return wrapper;
}

describe('module/sw-media/component/sidebar/sw-media-quickinfo-caption-link', () => {
    beforeEach(() => {
        jest.clearAllMocks();
        Shopware.Store.get('session').currentLocale = 'en-GB';
    });

    /** @characterization */
    it('should offer to select a video for an unlinked caption file', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.find('.sw-media-quickinfo-caption-link__row').exists()).toBe(false);
        expect(wrapper.emitted('link-change')).toEqual([[false]]);

        await wrapper.find('.sw-media-quickinfo-caption-link__select').trigger('click');

        expect(wrapper.getComponent<StubComponent>('.link-modal').props('captionFile')).toEqual(
            expect.objectContaining({ id: 'fr-file' }),
        );
    });

    /** @characterization */
    it('should show the linked video with the caption language and lead to its folder', async () => {
        jest.mocked(findLinkedVideo).mockResolvedValueOnce(linked as never);

        const wrapper = await createWrapper();

        expect(wrapper.find('.sw-media-quickinfo-caption-link__name').text()).toBe('tent-setup-guide.mp4');
        expect(wrapper.find('.sw-media-quickinfo-caption-link__language').text()).toBe('French');
        expect(wrapper.getComponent<StubComponent>('.router-link').props('to')).toEqual({
            name: 'sw.media.index',
            params: { folderId: 'videos' },
        });
        expect(wrapper.find('.sw-media-quickinfo-caption-link__select').exists()).toBe(false);
        expect(wrapper.emitted('link-change')).toEqual([[true]]);
    });

    /** @characterization */
    it('should reload the link after the file was linked in the modal', async () => {
        const wrapper = await createWrapper();

        await wrapper.find('.sw-media-quickinfo-caption-link__select').trigger('click');

        jest.mocked(findLinkedVideo).mockResolvedValueOnce(linked as never);
        wrapper.getComponent<StubComponent>('.link-modal').vm.$emit('caption-linked', 'fr-file');
        await flushPromises();

        expect(wrapper.find('.link-modal').exists()).toBe(false);
        expect(wrapper.find('.sw-media-quickinfo-caption-link__name').text()).toBe('tent-setup-guide.mp4');
        expect(wrapper.emitted('link-change')).toEqual([[false], [true]]);
    });

    /**
     * A SubRip file is linked as a WebVTT copy, so the sidebar kept showing the unlinked SubRip file.
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23622#discussion_r4785462512
     */
    it('should show the WebVTT copy in the media library after a SubRip file was linked', async () => {
        const emit = jest.spyOn(Shopware.Utils.EventBus, 'emit');
        const wrapper = await createWrapper({ fileExtension: 'srt' });

        await wrapper.find('.sw-media-quickinfo-caption-link__select').trigger('click');
        wrapper.getComponent<StubComponent>('.link-modal').vm.$emit('caption-linked', 'converted-file');
        await flushPromises();

        expect(wrapper.find('.link-modal').exists()).toBe(false);
        expect(emit).toHaveBeenCalledWith('sw-media-library-item-created', 'converted-file');
        expect(findLinkedVideo).toHaveBeenCalledTimes(1);

        emit.mockRestore();
    });

    /**
     * Linking a SubRip file stores a WebVTT copy, which needs the privilege to create media.
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23622#discussion_r4785860444
     */
    it('should not offer to link a SubRip file without the privilege to create media', async () => {
        const subRip = await createWrapper({ privileges: ['media.editor'], fileExtension: 'srt' });
        const webVtt = await createWrapper({ privileges: ['media.editor'] });

        expect(subRip.find('.sw-media-quickinfo-caption-link__select').attributes('disabled')).toBeDefined();
        expect(webVtt.find('.sw-media-quickinfo-caption-link__select').attributes('disabled')).toBeUndefined();
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/pull/23622#discussion_r4785331151
     */
    it('should not keep showing the video of the previous file when loading fails', async () => {
        jest.mocked(findLinkedVideo).mockResolvedValueOnce(linked as never);

        const wrapper = await createWrapper();

        jest.mocked(findLinkedVideo).mockRejectedValueOnce(new Error('failed'));
        await wrapper.setProps({ item: { id: 'other-file', fileName: 'other', fileExtension: 'vtt' } } as never);
        await flushPromises();

        expect(wrapper.find('.sw-media-quickinfo-caption-link__row').exists()).toBe(false);
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/pull/23622#discussion_r4785368326
     */
    it('should stay loading until the link of the selected file is loaded', async () => {
        let resolveFirst: (value: null) => void = () => {};

        jest.mocked(findLinkedVideo).mockReturnValueOnce(
            new Promise((resolve) => {
                resolveFirst = resolve;
            }) as never,
        );

        const wrapper = await createWrapper();

        jest.mocked(findLinkedVideo).mockReturnValueOnce(new Promise(() => {}) as never);
        await wrapper.setProps({ item: { id: 'other-file', fileName: 'other', fileExtension: 'vtt' } } as never);

        resolveFirst(null);
        await flushPromises();

        expect(wrapper.find('.sw-media-quickinfo-caption-link__select').attributes('disabled')).toBeDefined();
    });

    /**
     * A default caption switches captions on when the video starts, which is the decision of the merchant.
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23622#discussion_r4786175850
     */
    it('should unlink the file from its video without passing the default on', async () => {
        jest.mocked(findLinkedVideo).mockResolvedValueOnce(linked as never);

        const wrapper = await createWrapper();

        await wrapper.find('.sw-media-quickinfo-caption-link__unlink').trigger('click');
        await flushPromises();

        expect(saveVideoCaptions).toHaveBeenCalledWith('video', [german]);
        expect(notifySuccess).toHaveBeenCalledWith({
            message: 'sw-media.captions.notificationUnlinkedFromVideo {"language":"French","video":"tent-setup-guide.mp4"}',
        });
        expect(wrapper.find('.sw-media-quickinfo-caption-link__row').exists()).toBe(false);
        expect(wrapper.emitted('link-change')).toEqual([[true], [false]]);
    });

    /** @characterization */
    it('should not offer changes without the editor privilege', async () => {
        jest.mocked(findLinkedVideo).mockResolvedValueOnce(linked as never);

        const wrapper = await createWrapper({ canEdit: false });

        expect(wrapper.find('.sw-media-quickinfo-caption-link__unlink').exists()).toBe(false);
    });

    /** @characterization */
    it('should report when the linked video cannot be loaded', async () => {
        jest.mocked(findLinkedVideo).mockRejectedValueOnce(new Error('failed'));

        await createWrapper();

        expect(notifyError).toHaveBeenCalledWith({ message: 'sw-media.captions.notificationLoadError' });
    });
});
