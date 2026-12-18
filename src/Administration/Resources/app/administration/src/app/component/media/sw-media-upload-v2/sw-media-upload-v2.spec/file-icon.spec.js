/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import FileValidationService from 'src/app/service/file-validation.service';

let uploadListener = null;

async function createWrapper(props = {}) {
    uploadListener = null;

    const wrapper = mount(await wrapTestComponent('sw-media-upload-v2', { sync: true }), {
        props: {
            uploadTag: 'my-upload',
            allowMultiSelect: false,
            addFilesOnMultiselect: false,
            ...props,
        },
        global: {
            renderStubDefaultSlot: true,
            directives: {
                droppable: {},
            },
            stubs: {
                'sw-context-button': await wrapTestComponent('sw-context-button'),
                'sw-button-group': await wrapTestComponent('sw-button-group'),
                'sw-context-menu-item': await wrapTestComponent('sw-context-menu-item'),
                'sw-media-url-form': await wrapTestComponent('sw-media-url-form'),
                'sw-media-preview-v2': true,
                'sw-text-field': await wrapTestComponent('sw-text-field'),
                'sw-text-field-deprecated': await wrapTestComponent('sw-text-field-deprecated', { sync: true }),
                'sw-contextual-field': await wrapTestComponent('sw-contextual-field'),
                'sw-block-field': await wrapTestComponent('sw-block-field'),
                'sw-base-field': await wrapTestComponent('sw-base-field'),
                'sw-field-error': true,
                'sw-context-menu': await wrapTestComponent('sw-context-menu'),
                'mt-floating-ui': true,
                'sw-help-text': true,
                'router-link': true,
                'sw-loader': true,
                'sw-field-copyable': true,
                'sw-inheritance-switch': true,
                'sw-ai-copilot-badge': true,
                'mt-modal-root': true,
                'mt-modal': true,
            },
            provide: {
                fileValidationService: new FileValidationService(),
                validationService: {},
                mediaPresignedUploadService: {
                    prepareUpload: jest.fn(),
                    uploadToPresignedUrl: jest.fn(),
                    finalizeUpload: jest.fn(),
                },
                repositoryFactory: {
                    create: () => ({
                        create: () => ({}),
                        save: () => Promise.resolve({}),
                        saveAll: () => Promise.resolve({}),
                        sync: () => Promise.resolve({}),
                    }),
                },
                mediaService: {
                    addListener: (tag, listener) => {
                        uploadListener = listener;
                    },
                    addUploads: () => Promise.resolve(),
                    addUpload: () => Promise.resolve(),
                    removeByTag: () => {},
                    removeListener: () => null,
                },
            },
        },
    });
    await flushPromises();

    return wrapper;
}

async function submitUrlUpload(wrapper, url) {
    await wrapper.find('.sw-media-upload-v2__switch-mode').trigger('click');
    await flushPromises();
    await wrapper.find('.sw-media-upload-v2__button-url-upload').trigger('click');
    await flushPromises();

    await wrapper.find('#sw-field--url').setValue(url);
    await wrapper.find('.sw-media-url-form__submit-button').trigger('click');
    await flushPromises();
}

describe('src/app/component/media/sw-media-upload-v2 file icon in the single file preview', () => {
    beforeEach(() => {
        if (Shopware.Store.get('context')) {
            Shopware.Store.unregister('context');
        }

        Shopware.Store.register({
            id: 'context',
            state: () => ({
                app: {
                    config: {
                        settings: {
                            enableUrlFeature: true,
                        },
                    },
                },
                api: {
                    assetPath: 'http://localhost:8000/bundles/administration/',
                    authToken: {
                        token: 'testToken',
                    },
                },
            }),
        });
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'should show the file icon with its format for a selected document media entity',
        async () => {
            const wrapper = await createWrapper({
                source: {
                    fileName: 'invoice',
                    fileExtension: 'pdf',
                    mimeType: 'application/pdf',
                },
            });

            const preview = wrapper.find('.sw-media-upload-v2__preview.is--file-icon');

            expect(preview.exists()).toBe(true);
            expect(preview.find('.mt-file-icon__format').text()).toBe('PDF');
            expect(preview.find('.mt-file-icon').attributes('aria-label')).toBe('invoice.pdf');
            expect(wrapper.find('sw-media-preview-v2-stub').exists()).toBe(false);
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'should show the file icon with its format for a picked document file with use-file-data',
        async () => {
            const wrapper = await createWrapper({
                fileAccept: 'application/pdf',
                useFileData: true,
            });

            const fileInput = wrapper.find('.sw-media-upload-v2__file-input');
            Object.defineProperty(fileInput.element, 'files', {
                get: () => [
                    {
                        size: 1234,
                        name: 'dummy.pdf',
                        type: 'application/pdf',
                    },
                ],
            });

            await fileInput.trigger('change');
            await flushPromises();

            const preview = wrapper.find('.sw-media-upload-v2__preview.is--file-icon');

            expect(preview.exists()).toBe(true);
            expect(preview.find('.mt-file-icon__format').text()).toBe('PDF');
            expect(preview.find('.mt-file-icon').attributes('aria-label')).toBe('dummy.pdf');
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'should show the file icon with its format for a document uploaded by url',
        async () => {
            const wrapper = await createWrapper();

            await submitUrlUpload(wrapper, 'https://example.com/manual.pdf');

            const preview = wrapper.find('.sw-media-upload-v2__preview.is--file-icon');

            expect(preview.exists()).toBe(true);
            expect(preview.find('.mt-file-icon__format').text()).toBe('PDF');
            expect(wrapper.find('sw-media-preview-v2-stub').exists()).toBe(false);
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'should show the file icon without a format for a file of unknown type',
        async () => {
            const wrapper = await createWrapper({
                source: {
                    fileName: 'export',
                    fileExtension: 'xyz',
                    mimeType: 'application/octet-stream',
                },
            });

            const preview = wrapper.find('.sw-media-upload-v2__preview.is--file-icon');

            expect(preview.exists()).toBe(true);
            expect(preview.find('.mt-file-icon__format').exists()).toBe(false);
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'should label the file icon with the mime type when the file has no name',
        async () => {
            const wrapper = await createWrapper({
                source: {
                    fileName: null,
                    fileExtension: null,
                    mimeType: 'application/pdf',
                },
            });

            expect(wrapper.find('.mt-file-icon').attributes('aria-label')).toBe('application/pdf');
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'should show the plain page icon for a media entity whose file is missing',
        async () => {
            const wrapper = await createWrapper({
                source: {
                    fileName: null,
                    fileExtension: null,
                    mimeType: null,
                },
            });

            const preview = wrapper.find('.sw-media-upload-v2__preview.is--file-icon');

            expect(preview.exists()).toBe(true);
            expect(preview.find('.mt-file-icon__format').exists()).toBe(false);
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('should keep the preview for a source passed as string', async () => {
        const wrapper = await createWrapper({
            source: 'https://example.com/photo.jpg',
        });

        expect(wrapper.find('sw-media-preview-v2-stub').exists()).toBe(true);
        expect(wrapper.find('.sw-media-upload-v2__preview.is--file-icon').exists()).toBe(false);
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('should keep the image preview for a selected image', async () => {
        const wrapper = await createWrapper({
            source: {
                fileName: 'photo',
                fileExtension: 'jpg',
                mimeType: 'image/jpeg',
            },
        });

        expect(wrapper.find('sw-media-preview-v2-stub').exists()).toBe(true);
        expect(wrapper.find('.sw-media-upload-v2__preview.is--file-icon').exists()).toBe(false);
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'should warn about a selected video in a format not every browser plays',
        async () => {
            const wrapper = await createWrapper({
                source: {
                    fileName: 'trailer',
                    fileExtension: 'mov',
                    mimeType: 'video/quicktime',
                },
            });

            const preview = wrapper.find('.sw-media-upload-v2__preview.is--file-icon');

            expect(preview.find('.mt-file-icon__format').text()).toBe('MOV');
            expect(preview.find('.sw-media-upload-v2__warning-icon').exists()).toBe(true);
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'should warn about a picked audio file in a format not every browser plays',
        async () => {
            const wrapper = await createWrapper({
                fileAccept: 'audio/*',
                useFileData: true,
            });

            const fileInput = wrapper.find('.sw-media-upload-v2__file-input');
            Object.defineProperty(fileInput.element, 'files', {
                get: () => [
                    {
                        size: 1234,
                        name: 'song.flac',
                        type: 'audio/x-flac',
                    },
                ],
            });

            await fileInput.trigger('change');
            await flushPromises();

            expect(wrapper.find('.sw-media-upload-v2__warning-icon').exists()).toBe(true);
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0']).each([
        ['an mp3', 'https://example.com/voice-sample.mp3', 'MP3'],
        ['an mp4', 'https://example.com/trailer.mp4', 'MP4'],
    ])('should not warn about %s url, whose extension also has a mime type no browser plays', async (_name, url, format) => {
        const wrapper = await createWrapper({
            source: new URL(url),
        });

        const preview = wrapper.find('.sw-media-upload-v2__preview.is--file-icon');

        expect(preview.find('.mt-file-icon__format').text()).toBe(format);
        expect(preview.find('.sw-media-upload-v2__warning-icon').exists()).toBe(false);
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'should warn about a url of a video in a format not every browser plays',
        async () => {
            const wrapper = await createWrapper({
                source: new URL('https://example.com/trailer.mov'),
            });

            expect(wrapper.find('.sw-media-upload-v2__warning-icon').exists()).toBe(true);
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0']).each([
        ['a document', 'application/pdf', 'pdf'],
        ['a playable video', 'video/mp4', 'mp4'],
        ['a playable audio file', 'audio/mpeg', 'mp3'],
    ])('should not warn about %s', async (_description, mimeType, fileExtension) => {
        const wrapper = await createWrapper({
            source: {
                fileName: 'file',
                fileExtension,
                mimeType,
            },
        });

        expect(wrapper.find('.sw-media-upload-v2__preview.is--file-icon').exists()).toBe(true);
        expect(wrapper.find('.sw-media-upload-v2__warning-icon').exists()).toBe(false);
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('should drop the file icon when the url upload fails', async () => {
        const wrapper = await createWrapper();

        await submitUrlUpload(wrapper, 'https://example.com/missing.pdf');
        expect(wrapper.find('.sw-media-upload-v2__preview.is--file-icon').exists()).toBe(true);

        uploadListener({
            action: 'media-upload-fail',
            payload: { targetId: 'media-id', error: new Error('404 Not Found') },
        });
        await flushPromises();

        expect(wrapper.find('.sw-media-upload-v2__preview.is--file-icon').exists()).toBe(false);
        expect(wrapper.find('.sw-media-upload-v2__preview.is--fallback').exists()).toBe(true);
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('should keep the image preview for an image uploaded by url', async () => {
        const wrapper = await createWrapper();

        await submitUrlUpload(wrapper, 'https://example.com/photo.jpg');

        expect(wrapper.find('sw-media-preview-v2-stub').exists()).toBe(true);
        expect(wrapper.find('.sw-media-upload-v2__preview.is--file-icon').exists()).toBe(false);
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('should keep the image preview for an image url passed as source', async () => {
        const wrapper = await createWrapper({
            source: new URL('https://example.com/photo.jpg'),
        });

        expect(wrapper.find('sw-media-preview-v2-stub').exists()).toBe(true);
        expect(wrapper.find('.sw-media-upload-v2__preview.is--file-icon').exists()).toBe(false);
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0']).each([
        ['a fragment', 'https://example.com/photo.jpg#preview'],
        ['a slash in the query', 'https://example.com/photo.jpg?cache=/revision'],
        ['a dot in the query', 'https://example.com/photo.jpg?download=report.pdf'],
        ['a query and a fragment', 'https://example.com/photo.jpg?cache=/revision#preview'],
    ])('should keep the image preview for an image url with %s passed as source', async (_description, href) => {
        const source = new URL(href);
        const wrapper = await createWrapper({ source });

        expect(wrapper.find('sw-media-preview-v2-stub').exists()).toBe(true);
        expect(wrapper.find('.sw-media-upload-v2__preview.is--file-icon').exists()).toBe(false);
        expect(source.href).toBe(href);
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'should name the file icon of a document url without its query and fragment',
        async () => {
            const wrapper = await createWrapper({
                source: new URL('https://example.com/manual.pdf?cache=/revision#page=2'),
            });

            const preview = wrapper.find('.sw-media-upload-v2__preview.is--file-icon');

            expect(preview.find('.mt-file-icon__format').text()).toBe('PDF');
            expect(preview.find('.mt-file-icon').attributes('aria-label')).toBe('manual.pdf');
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'should show the file icon with its format for a document url passed as source',
        async () => {
            const wrapper = await createWrapper({
                source: new URL('https://example.com/manual.pdf?version=2'),
            });

            const preview = wrapper.find('.sw-media-upload-v2__preview.is--file-icon');

            expect(preview.exists()).toBe(true);
            expect(preview.find('.mt-file-icon__format').text()).toBe('PDF');
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('should show the plain page icon for a url without a file extension', async () => {
        const wrapper = await createWrapper({
            source: new URL('https://example.com/download'),
        });

        const preview = wrapper.find('.sw-media-upload-v2__preview.is--file-icon');

        expect(preview.exists()).toBe(true);
        expect(preview.find('.mt-file-icon__format').exists()).toBe(false);
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'should show the plain page icon for a url with an unknown file extension',
        async () => {
            const wrapper = await createWrapper({
                source: new URL('https://example.com/archive.xyz'),
            });

            const preview = wrapper.find('.sw-media-upload-v2__preview.is--file-icon');

            expect(preview.exists()).toBe(true);
            expect(preview.find('.mt-file-icon__format').exists()).toBe(false);
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('should show the plain page icon for a url without a file name', async () => {
        const wrapper = await createWrapper({
            source: new URL('https://example.com/'),
        });

        const preview = wrapper.find('.sw-media-upload-v2__preview.is--file-icon');

        expect(preview.exists()).toBe(true);
        expect(preview.find('.mt-file-icon__format').exists()).toBe(false);
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'should not apply the file name of a url upload to a url passed as source',
        async () => {
            const wrapper = await createWrapper();

            await submitUrlUpload(wrapper, 'https://example.com/manual.pdf');
            await wrapper.setProps({ source: new URL('https://example.com/photo.jpg') });

            expect(wrapper.find('sw-media-preview-v2-stub').exists()).toBe(true);
            expect(wrapper.find('.sw-media-upload-v2__preview.is--file-icon').exists()).toBe(false);
        },
    );
});
