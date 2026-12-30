/**
 * @sw-package discovery
 */
import { flushPromises, mount } from '@vue/test-utils';
import type { ComponentPublicInstance } from 'vue';
import { saveVideoCaptions } from 'src/app/service/video-caption.service';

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
}));

const files = [
    { id: 'en-file', fileName: 'tent-setup-guide.en', fileExtension: 'vtt' },
    { id: 'de-file', fileName: 'tent-setup-guide.de', fileExtension: 'vtt' },
];

function translate(key: string, values?: Record<string, unknown>): string {
    return values ? `${key} ${JSON.stringify(values)}` : key;
}

function createVideo(captions: unknown[]) {
    return { id: 'video', fileName: 'tent-setup-guide', fileExtension: 'mp4', metaData: { video: { captions } } };
}

async function createWrapper(captions: unknown[], { canEdit = true, editable = true } = {}) {
    const wrapper = mount(await wrapTestComponent('sw-media-quickinfo-captions', { sync: true }), {
        props: { item: createVideo(captions) as never, editable },
        global: {
            mocks: { $t: translate },
            directives: { tooltip: {} },
            provide: {
                acl: { can: () => canEdit },
                repositoryFactory: { create: () => ({ search: jest.fn(() => Promise.resolve(files)) }) },
            },
            stubs: {
                'sw-media-collapse': { template: '<section><slot name="content" /></section>' },
                'mt-icon': true,
                'mt-button': {
                    props: ['disabled'],
                    emits: ['click'],
                    template: '<button :disabled="disabled" @click="$emit(\'click\')"><slot /></button>',
                },
                'sw-media-modal-captions-add': { props: ['video'], template: '<div class="add-modal" />' },
                'sw-media-modal-caption-details': {
                    props: ['video', 'caption', 'file'],
                    template: '<div class="details-modal" />',
                },
            },
        },
    });

    await flushPromises();

    return wrapper;
}

describe('module/sw-media/component/sidebar/sw-media-quickinfo-captions', () => {
    beforeEach(() => {
        jest.clearAllMocks();
        Shopware.Store.get('session').currentLocale = 'en-GB';
    });

    /** @characterization */
    it('should list the captions with language, label and file name, the default first', async () => {
        const wrapper = await createWrapper([
            { mediaId: 'en-file', language: 'en', label: null, default: false },
            { mediaId: 'de-file', language: 'de', label: 'Deutsch', default: true },
        ]);

        const rows = wrapper.findAll('.sw-media-quickinfo-captions__row');

        expect(rows).toHaveLength(2);
        expect(rows[0].find('.sw-media-quickinfo-captions__language').text()).toBe('German · Deutsch');
        expect(rows[0].find('.sw-media-quickinfo-captions__file-name').text()).toBe('tent-setup-guide.de.vtt');
        expect(rows[0].find('.sw-media-quickinfo-captions__default').exists()).toBe(true);
        expect(rows[1].find('.sw-media-quickinfo-captions__language').text()).toBe('English');
        expect(rows[1].find('.sw-media-quickinfo-captions__default').exists()).toBe(false);
    });

    /** @characterization */
    it('should only show the add button for a video without captions', async () => {
        const wrapper = await createWrapper([]);

        expect(wrapper.find('.sw-media-quickinfo-captions__list').exists()).toBe(false);
        expect(wrapper.find('.sw-media-quickinfo-captions__add').exists()).toBe(true);
    });

    /** @characterization */
    it('should open the add modal for the video', async () => {
        const wrapper = await createWrapper([]);

        await wrapper.find('.sw-media-quickinfo-captions__add').trigger('click');

        expect(wrapper.find('.add-modal').exists()).toBe(true);
    });

    /** @characterization */
    it('should open the details of a caption with its file', async () => {
        const wrapper = await createWrapper([{ mediaId: 'en-file', language: 'en', label: null, default: true }]);

        await wrapper.find('.sw-media-quickinfo-captions__row-main').trigger('click');

        const modal = wrapper.getComponent<StubComponent>('.details-modal');

        expect(modal.props('caption')).toEqual({ mediaId: 'en-file', language: 'en', label: null, default: true });
        expect(modal.props('file')).toEqual(files[0]);
    });

    /**
     * A default caption switches captions on when the video starts, which is the decision of the merchant.
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23622#discussion_r4786175850
     */
    it('should not pass the default on when the default caption is unlinked', async () => {
        const wrapper = await createWrapper([
            { mediaId: 'en-file', language: 'en', label: null, default: true },
            { mediaId: 'de-file', language: 'de', label: null, default: false },
        ]);

        await wrapper.find('.sw-media-quickinfo-captions__unlink').trigger('click');
        await flushPromises();

        expect(saveVideoCaptions).toHaveBeenCalledWith('video', [
            { mediaId: 'de-file', language: 'de', label: null, default: false },
        ]);
        expect(notifySuccess).toHaveBeenCalledWith({
            message: 'sw-media.captions.notificationUnlinked {"language":"English"}',
        });
    });

    /**
     * Unlinking a second caption before the video was reloaded saved the outdated list,
     * which linked the first caption again.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23622#discussion_r4785608759
     */
    it('should block changes until the saved video is reloaded', async () => {
        const german = { mediaId: 'de-file', language: 'de', label: null, default: false };
        const wrapper = await createWrapper([{ mediaId: 'en-file', language: 'en', label: null, default: false }, german]);

        Shopware.Utils.EventBus.emit('sw-media-library-item-updated', 'video' as never);
        await flushPromises();

        const unlinkButtons = wrapper.findAll('.sw-media-quickinfo-captions__unlink');

        expect(unlinkButtons.every((button) => button.attributes('disabled') !== undefined)).toBe(true);
        expect(wrapper.find('.sw-media-quickinfo-captions__add').attributes('disabled')).toBeDefined();

        await unlinkButtons[1].trigger('click');
        await flushPromises();

        expect(saveVideoCaptions).not.toHaveBeenCalled();

        await wrapper.setProps({ item: createVideo([german]) } as never);
        await flushPromises();

        expect(wrapper.find('.sw-media-quickinfo-captions__unlink').attributes('disabled')).toBeUndefined();
        expect(wrapper.find('.sw-media-quickinfo-captions__add').attributes('disabled')).toBeUndefined();
    });

    /** @characterization */
    it('should report when unlinking fails', async () => {
        jest.mocked(saveVideoCaptions).mockRejectedValueOnce(new Error('failed'));

        const wrapper = await createWrapper([{ mediaId: 'en-file', language: 'en', label: null, default: true }]);

        await wrapper.find('.sw-media-quickinfo-captions__unlink').trigger('click');
        await flushPromises();

        expect(notifyError).toHaveBeenCalledWith({ message: 'sw-media.captions.notificationSaveError' });
    });

    /** @characterization */
    it('should not offer changes without the editor privilege', async () => {
        const wrapper = await createWrapper([{ mediaId: 'en-file', language: 'en', label: null, default: true }], {
            canEdit: false,
        });

        expect(wrapper.find('.sw-media-quickinfo-captions__unlink').exists()).toBe(false);
        expect(wrapper.find('.sw-media-quickinfo-captions__add').attributes('disabled')).toBeDefined();

        await wrapper.find('.sw-media-quickinfo-captions__row-main').trigger('click');

        expect(wrapper.find('.details-modal').exists()).toBe(false);
    });

    /** @characterization */
    it('should be read-only where media is not editable', async () => {
        const wrapper = await createWrapper([{ mediaId: 'en-file', language: 'en', label: null, default: true }], {
            editable: false,
        });

        expect(wrapper.find('.sw-media-quickinfo-captions__add').exists()).toBe(false);
        expect(wrapper.find('.sw-media-quickinfo-captions__unlink').exists()).toBe(false);
    });
});
