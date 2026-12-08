/**
 * @sw-package discovery
 */
import { flushPromises, mount } from '@vue/test-utils';
import 'src/module/sw-media/mixin/media-sidebar-modal.mixin';

const video = { mimeType: 'video/mp4', mediaType: { name: 'VIDEO' } };
const webVttFile = { mimeType: 'text/vtt', fileExtension: 'vtt', mediaType: { name: 'BINARY' } };
const subRipFile = { mimeType: 'application/x-subrip', fileExtension: 'srt', mediaType: { name: 'BINARY' } };

async function createWrapper(item: Record<string, unknown> = {}) {
    const wrapper = mount(await wrapTestComponent('sw-media-quickinfo', { sync: true }), {
        props: {
            item: {
                getEntityName: () => 'media',
                id: 'media-id',
                fileName: 'demo',
                fileExtension: 'jpg',
                hasFile: true,
                ...item,
            } as never,
            editable: true,
        },
        global: {
            provide: {
                repositoryFactory: { create: () => ({ get: () => Promise.resolve(null) }) },
                systemConfigApiService: {
                    getValues: () => Promise.resolve({}),
                    getSchema: () => Promise.resolve([]),
                },
                mediaService: {},
                customFieldDataProviderService: { getCustomFieldSets: () => Promise.resolve([]) },
            },
            stubs: {
                'sw-media-collapse': { template: '<div><slot name="content" /></div>' },
                'sw-media-quickinfo-captions': { template: '<div class="captions" />' },
                'sw-media-quickinfo-caption-link': {
                    emits: ['link-change'],
                    template: '<button class="caption-link" @click="$emit(\'link-change\', true)" />',
                },
                'sw-media-caption-preview': {
                    props: ['mediaId'],
                    template: '<div class="caption-preview">{{ mediaId }}</div>',
                },
                'sw-media-preview-v2': { template: '<div class="media-preview" />' },
                'sw-media-quickinfo-usage': { template: '<div class="usage" />' },
                'sw-media-quickinfo-metadata-item': true,
                'sw-media-tag': true,
                'sw-custom-field-set-renderer': true,
                'sw-confirm-field': true,
                'sw-external-link': true,
                'sw-help-text': true,
                'sw-ai-copilot-badge': true,
                'mt-button': true,
            },
        },
    });

    await flushPromises();

    return wrapper;
}

describe('module/sw-media/component/sidebar/sw-media-quickinfo - captions', () => {
    /** @characterization */
    it('should show the captions section only for videos', async () => {
        const videoWrapper = await createWrapper(video);
        const imageWrapper = await createWrapper();

        expect(videoWrapper.find('.captions').exists()).toBe(true);
        expect(videoWrapper.find('.caption-link').exists()).toBe(false);
        expect(imageWrapper.find('.captions').exists()).toBe(false);
    });

    /** @characterization */
    it('should show the text and the linked video of a caption file instead of the media preview', async () => {
        const wrapper = await createWrapper(webVttFile);

        expect(wrapper.find('.caption-preview').text()).toBe('media-id');
        expect(wrapper.find('.media-preview').exists()).toBe(false);
        expect(wrapper.find('.caption-link').exists()).toBe(true);
        expect(wrapper.find('.captions').exists()).toBe(false);
    });

    /** @characterization */
    it('should offer to link a SubRip file to a video without a text preview', async () => {
        const wrapper = await createWrapper(subRipFile);

        expect(wrapper.find('.caption-link').exists()).toBe(true);
        expect(wrapper.find('.caption-preview').exists()).toBe(false);
    });

    /** @characterization */
    it('should hide the usage of a caption file that is linked to a video', async () => {
        const wrapper = await createWrapper(webVttFile);

        expect(wrapper.find('.usage').exists()).toBe(true);

        await wrapper.find('.caption-link').trigger('click');

        expect(wrapper.find('.usage').exists()).toBe(false);
    });
});
