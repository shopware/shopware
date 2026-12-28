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

const english = { mediaId: 'en-file', language: 'en', label: null, default: true };
const german = { mediaId: 'de-file', language: 'de', label: 'Deutsch', default: false };

function translate(key: string, values?: Record<string, unknown>): string {
    return values ? `${key} ${JSON.stringify(values)}` : key;
}

async function createWrapper(caption: typeof english | typeof german, captions: unknown[] = [english, german]) {
    const wrapper = mount(await wrapTestComponent('sw-media-modal-caption-details', { sync: true }), {
        props: {
            video: { id: 'video', metaData: { video: { captions } } } as never,
            caption,
            file: { id: caption.mediaId, fileName: 'tent-setup-guide.de', fileExtension: 'vtt' } as never,
        },
        global: {
            mocks: { $t: translate },
            stubs: {
                'sw-modal': {
                    props: ['title'],
                    template: '<section><h2>{{ title }}</h2><slot /><footer><slot name="modal-footer" /></footer></section>',
                },
                'mt-icon': true,
                'mt-button': {
                    props: ['disabled'],
                    emits: ['click'],
                    template: '<button :disabled="disabled" @click="$emit(\'click\')"><slot /></button>',
                },
                'mt-select': {
                    props: ['modelValue', 'options', 'error'],
                    emits: ['update:modelValue'],
                    template: '<div class="language-select" />',
                },
                'mt-text-field': {
                    props: ['modelValue', 'placeholder'],
                    emits: ['update:modelValue'],
                    template:
                        '<input class="label-field" :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
                },
                'mt-checkbox': {
                    props: ['checked', 'disabled'],
                    emits: ['update:checked'],
                    template:
                        '<input type="checkbox" :checked="checked" :disabled="disabled" @change="$emit(\'update:checked\', $event.target.checked)" />',
                },
            },
        },
    });

    await flushPromises();

    return wrapper;
}

describe('module/sw-media/component/sw-media-modal-caption-details', () => {
    beforeEach(() => {
        jest.clearAllMocks();
        Shopware.Store.get('session').currentLocale = 'en-GB';
    });

    /** @characterization */
    it('should show the caption with its file, language and label', async () => {
        const wrapper = await createWrapper(german);

        expect(wrapper.find('h2').text()).toBe('sw-media.captions.detailsModal.title {"language":"German"}');
        expect(wrapper.find('.sw-media-modal-caption-details__file-name').text()).toBe('tent-setup-guide.de.vtt');
        expect(wrapper.getComponent<StubComponent>('.language-select').props('modelValue')).toBe('de');
        expect(wrapper.find<HTMLInputElement>('.label-field').element.value).toBe('Deutsch');
        expect(wrapper.find<HTMLInputElement>('input[type="checkbox"]').element.checked).toBe(false);
    });

    /** @characterization */
    it('should move the default to the edited caption', async () => {
        const wrapper = await createWrapper(german);

        await wrapper.find('.label-field').setValue('  German (DE)  ');
        await wrapper.find('input[type="checkbox"]').setValue(true);
        await wrapper.find('.sw-media-modal-caption-details__save').trigger('click');
        await flushPromises();

        expect(saveVideoCaptions).toHaveBeenCalledWith('video', [
            { mediaId: 'en-file', language: 'en', label: null, default: false },
            { mediaId: 'de-file', language: 'de', label: 'German (DE)', default: true },
        ]);
        expect(notifySuccess).toHaveBeenCalledWith({ message: 'sw-media.captions.notificationSaved' });
        expect(wrapper.emitted('modal-close')).toHaveLength(1);
    });

    /** @characterization */
    it('should store an emptied label as none', async () => {
        const wrapper = await createWrapper(german);

        await wrapper.find('.label-field').setValue('   ');
        await wrapper.find('.sw-media-modal-caption-details__save').trigger('click');
        await flushPromises();

        expect(saveVideoCaptions).toHaveBeenCalledWith('video', [english, { ...german, label: null }]);
    });

    /** @characterization */
    it('should not let a second caption take a language the video already has', async () => {
        const wrapper = await createWrapper(german);

        wrapper.getComponent<StubComponent>('.language-select').vm.$emit('update:modelValue', 'en');
        await flushPromises();

        expect(wrapper.getComponent<StubComponent>('.language-select').props('error')).toEqual({
            detail: 'sw-media.captions.detailsModal.errorLanguageTaken {"language":"English"}',
        });
        expect(wrapper.find('.sw-media-modal-caption-details__save').attributes('disabled')).toBeDefined();

        await wrapper.find('.sw-media-modal-caption-details__save').trigger('click');

        expect(saveVideoCaptions).not.toHaveBeenCalled();
    });

    /**
     * A default caption switches captions on when the video starts, which is the decision of the merchant.
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23622#discussion_r4786175850
     */
    it('should let the default caption give up being the default', async () => {
        const wrapper = await createWrapper(english);
        const checkbox = wrapper.find('input[type="checkbox"]');

        expect(checkbox.attributes('disabled')).toBeUndefined();

        await checkbox.setValue(false);
        await wrapper.find('.sw-media-modal-caption-details__save').trigger('click');
        await flushPromises();

        expect(saveVideoCaptions).toHaveBeenCalledWith('video', [{ ...english, default: false }, german]);
    });

    /** @characterization */
    it('should keep a language tag the list does not offer', async () => {
        const brazilian = { mediaId: 'de-file', language: 'pt-BR', label: 'Português', default: false };
        const wrapper = await createWrapper(brazilian, [english, brazilian]);

        const options = wrapper.getComponent<StubComponent>('.language-select').props('options') as { value: string }[];

        expect(options[0].value).toBe('pt-BR');
    });

    /** @characterization */
    it('should keep the modal open and report when saving fails', async () => {
        jest.mocked(saveVideoCaptions).mockRejectedValueOnce(new Error('failed'));

        const wrapper = await createWrapper(german);

        await wrapper.find('.sw-media-modal-caption-details__save').trigger('click');
        await flushPromises();

        expect(notifyError).toHaveBeenCalledWith({ message: 'sw-media.captions.notificationSaveError' });
        expect(wrapper.emitted('modal-close')).toBeUndefined();
    });
});
