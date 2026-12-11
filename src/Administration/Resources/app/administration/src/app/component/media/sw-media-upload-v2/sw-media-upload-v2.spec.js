/* eslint-disable sw-test-rules/test-file-max-lines-warning */

/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import FileValidationService from 'src/app/service/file-validation.service';
import { startC2pa } from 'src/core/helper/ai-origin.helper';

jest.mock('src/core/helper/ai-origin.helper', () => ({ startC2pa: jest.fn(() => Promise.resolve({})) }));

let repositoryFactoryMock;
let mediaServiceMock;
async function createWrapper(customOptions = {}) {
    repositoryFactoryMock = {
        create: () => ({}),
        save: () => Promise.resolve({}),
        saveAll: () => Promise.resolve({}),
        sync: () => Promise.resolve({}),
    };
    mediaServiceMock = {
        addListener: jest.fn(),
        addUploads: () => Promise.resolve(),
        addUpload: () => Promise.resolve(),
        removeByTag: () => {},
        removeListener: () => null,
    };

    return mount(await wrapTestComponent('sw-media-upload-v2', { sync: true }), {
        props: {
            uploadTag: 'my-upload',
            addFilesOnMultiselect: true,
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
                    create: () => repositoryFactoryMock,
                },
                mediaService: mediaServiceMock,
            },
        },
        ...customOptions,
    });
}

let fileInput = null;
let fileInputValue = '';
let fileInputFilesGet;
let fileInputValueGet;
let fileInputValueSet;

describe('src/app/component/media/sw-media-upload-v2', () => {
    let wrapper;

    beforeEach(async () => {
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

        wrapper = await createWrapper();
        await flushPromises();

        fileInput = wrapper.find('.sw-media-upload-v2__file-input');

        fileInputFilesGet = jest.fn();
        fileInputValueGet = jest.fn().mockReturnValue(fileInputValue);
        fileInputValueSet = jest.fn().mockImplementation((v) => {
            fileInputValue = v;
        });

        Object.defineProperty(fileInput.element, 'files', {
            get: fileInputFilesGet,
        });

        Object.defineProperty(fileInput.element, 'value', {
            get: fileInputValueGet,
            set: fileInputValueSet,
        });
    });

    /**
     * The media upload accepted only images, so PDF files could not be selected.
     * @regression
     * @see https://github.com/shopware/shopware/issues/806
     */
    /** @characterization */
    it('starts the C2PA SDK in the background, so the AI origin of a first upload is detected without waiting', () => {
        expect(startC2pa).toHaveBeenCalled();
    });

    it('should contain the default accept value', async () => {
        expect(fileInput.attributes().accept).toBe('*/*');
    });

    it('should contain "application/pdf" value', async () => {
        await wrapper.setProps({
            fileAccept: 'application/pdf',
        });

        expect(fileInput.attributes().accept).toBe('application/pdf');
    });

    it('should contain "image/jpeg","image/gif","image/png" values', async () => {
        await wrapper.setProps({
            fileAccept: 'image/jpeg,image/gif,image/png',
        });

        expect(fileInput.attributes().accept).toBe('image/jpeg,image/gif,image/png');
    });

    it('should contain mixed content-types value', async () => {
        await wrapper.setProps({
            fileAccept: 'image/jpeg,image/gif,image/png,application/pdf,image/x-eps',
        });

        expect(fileInput.attributes().accept).toBe('image/jpeg,image/gif,image/png,application/pdf,image/x-eps');
    });

    it('should contain all content-types value', async () => {
        await wrapper.setProps({
            fileAccept: '*/*',
        });

        expect(fileInput.attributes().accept).toBe('*/*');
    });

    it('context button should be enabled', async () => {
        await wrapper.setProps({
            variant: 'compact',
        });
        await wrapper.setData({
            isUploadUrlFeatureEnabled: true,
        });
        await flushPromises();

        const uploadButton = wrapper.find('.sw-media-upload-v2__button-context-menu');
        expect(uploadButton.exists()).toBeTruthy();
    });

    it('context button should be disabled', async () => {
        await wrapper.setProps({
            variant: 'compact',
            disabled: true,
        });
        await wrapper.setData({
            isUploadUrlFeatureEnabled: true,
        });
        await flushPromises();

        const uploadButton = wrapper.find('.sw-media-upload-v2__button-context-menu');
        expect(uploadButton.attributes().disabled).toBe('');
    });

    it('context button switch mode should be enabled', async () => {
        await wrapper.setData({
            isUploadUrlFeatureEnabled: true,
        });

        const switchModeButton = wrapper.find('.sw-media-upload-v2__switch-mode');
        expect(switchModeButton.exists()).toBeTruthy();
    });

    it('context button switch mode should be disabled', async () => {
        await wrapper.setProps({
            disabled: true,
        });
        await wrapper.setData({
            isUploadUrlFeatureEnabled: true,
        });
        await flushPromises();

        const switchModeButton = wrapper.find('.sw-media-upload-v2__switch-mode');
        expect(switchModeButton.attributes().class).toBe('sw-context-button is--disabled sw-media-upload-v2__switch-mode');
    });

    it('remove icon should be enabled', async () => {
        await wrapper.setProps({
            source: '1a2b3c',
        });

        const removeIcon = wrapper.find('.sw-media-upload-v2__remove-icon');
        expect(removeIcon.exists()).toBeTruthy();
    });

    it('remove icon should be disabled', async () => {
        await wrapper.setProps({
            source: '1a2b3c',
            disabled: true,
        });

        const removeIcon = wrapper.find('.sw-media-upload-v2__remove-icon');
        expect(removeIcon.exists()).toBeFalsy();
    });

    it('upload button should be enabled', async () => {
        const uploadButton = wrapper.find('.sw-media-upload-v2__button.upload');
        expect(uploadButton.attributes().disabled).toBeUndefined();
    });

    it('upload button should be disabled', async () => {
        await wrapper.setProps({
            disabled: true,
        });

        const uploadButton = wrapper.find('.sw-media-upload-v2__button.upload');
        expect(uploadButton.attributes().disabled).toBeDefined();
    });

    it('open media sidebar button should be enabled', async () => {
        wrapper = mount(
            {
                template:
                    '<sw-media-upload-v2 uploadTag="jest-upload" :addFilesOnMultiselect="true" @media-upload-sidebar-open="()=>{}"/>',
            },
            {
                attachTo: document.body,
                global: {
                    renderStubDefaultSlot: true,
                    directives: {
                        droppable: {},
                    },
                    stubs: {
                        'sw-media-upload-v2': await wrapTestComponent('sw-media-upload-v2'),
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
                            addListener: () => {},
                            addUploads: () => Promise.resolve(),
                            addUpload: () => Promise.resolve(),
                            removeByTag: () => {},
                            removeListener: () => null,
                        },
                        configService: {
                            getConfig: () =>
                                Promise.resolve({
                                    settings: {
                                        enableUrlFeature: true,
                                    },
                                }),
                        },
                    },
                },
            },
        );
        await flushPromises();

        const uploadButton = wrapper.find('.sw-media-upload-v2__button.open-media-sidebar');
        expect(uploadButton.attributes().disabled).toBeUndefined();
    });

    it('open media sidebar button should be disabled', async () => {
        wrapper = mount(
            {
                template:
                    '<sw-media-upload-v2 uploadTag="jest-upload" :disabled="true" :addFilesOnMultiselect="true" @media-upload-sidebar-open="()=>{}"/>',
            },
            {
                attachTo: document.body,
                global: {
                    renderStubDefaultSlot: true,
                    directives: {
                        droppable: {},
                    },
                    stubs: {
                        'sw-media-upload-v2': await wrapTestComponent('sw-media-upload-v2'),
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
                            addListener: () => {},
                            addUploads: () => Promise.resolve(),
                            addUpload: () => Promise.resolve(),
                            removeByTag: () => {},
                            removeListener: () => null,
                        },
                        configService: {
                            getConfig: () =>
                                Promise.resolve({
                                    settings: {
                                        enableUrlFeature: true,
                                    },
                                }),
                        },
                    },
                },
            },
        );
        await flushPromises();

        const uploadButton = wrapper.find('.sw-media-upload-v2__button.open-media-sidebar');
        expect(uploadButton.attributes().disabled).toBeDefined();
    });

    it('context button switch mode should change input type when clicking on menu item', async () => {
        await wrapper.setData({
            isUploadUrlFeatureEnabled: true,
            inputType: 'file-upload',
        });

        const switchModeButton = wrapper.find('.sw-media-upload-v2__switch-mode');
        expect(switchModeButton.exists()).toBeTruthy();

        fileInput = wrapper.find('.sw-media-upload-v2__file-input');
        expect(fileInput.exists()).toBeTruthy();

        let contextButton = wrapper.find('.sw-media-upload-v2__switch-mode');
        await contextButton.trigger('click');
        await flushPromises();

        let switchToUrlModeBtn = switchModeButton.find('.sw-media-upload-v2__button-url-upload');
        expect(switchToUrlModeBtn.exists()).toBeTruthy();

        let switchToFileModeBtn = switchModeButton.find('.sw-media-upload-v2__button-file-upload');
        expect(switchToFileModeBtn.exists()).toBeFalsy();

        await switchToUrlModeBtn.trigger('click');

        contextButton = wrapper.find('.sw-media-upload-v2__switch-mode');
        await contextButton.trigger('click');

        switchToFileModeBtn = switchModeButton.find('.sw-media-upload-v2__button-file-upload');
        switchToUrlModeBtn = switchModeButton.find('.sw-media-upload-v2__button-url-upload');

        expect(switchToFileModeBtn.exists()).toBeTruthy();
        expect(switchToUrlModeBtn.exists()).toBeFalsy();

        const urlForm = wrapper.find('.sw-media-upload-v2__url-form');

        expect(urlForm.exists()).toBeTruthy();
    });

    it('should show media form when select upload by url option', async () => {
        await wrapper.setData({
            isUploadUrlFeatureEnabled: true,
            inputType: 'file-upload',
        });
        await flushPromises();

        expect(wrapper.vm.inputType).toBe('file-upload');

        const contextButton = wrapper.find('.sw-media-upload-v2__switch-mode');
        await contextButton.trigger('click');
        await flushPromises();

        const uploadOption = wrapper.find('.sw-context-menu-item');
        expect(uploadOption.text()).toBe('global.sw-media-upload-v2.buttonUrlUpload');
    });

    it('should show error notification able file type is not suitable', async () => {
        wrapper.vm.createNotificationError = jest.fn();

        await wrapper.setProps({
            fileAccept: 'image/jpg',
        });

        fileInputValue = 'dummy.pdf';
        fileInputFilesGet.mockReturnValue([
            {
                size: 12345,
                name: 'dummy.pdf',
                type: 'application/pdf',
            },
        ]);

        await fileInput.trigger('change');

        expect(wrapper.vm.createNotificationError).toHaveBeenCalledWith({
            message: 'global.sw-media-upload-v2.notification.invalidFileType.message',
        });
    });

    it('should show error notification able file size is not suitable', async () => {
        wrapper.vm.createNotificationError = jest.fn();

        await wrapper.setProps({
            fileAccept: 'image/jpg',
            maxFileSize: 2000,
        });

        fileInputValue = 'dummy.jpg';
        fileInputFilesGet.mockReturnValue([
            {
                size: 12345,
                name: 'dummy.jpg',
                type: 'image/jpg',
            },
        ]);

        await fileInput.trigger('change');

        expect(wrapper.vm.createNotificationError).toHaveBeenCalledWith({
            message: 'global.sw-media-upload-v2.notification.invalidFileSize.message',
        });
    });

    it('should remove media item on failed upload event', async () => {
        wrapper.vm.onRemoveMediaItem = jest.fn();

        wrapper.vm.handleMediaServiceUploadEvent({
            action: 'media-upload-fail',
            payload: {
                error: {
                    response: {
                        data: {
                            errors: [
                                {
                                    detail: 'SVG files with active content are not allowed.',
                                },
                            ],
                        },
                    },
                },
            },
        });

        expect(wrapper.vm.onRemoveMediaItem).toHaveBeenCalled();
    });

    it('should able emit "media-upload-add-file" event when file type and file size are matched', async () => {
        await wrapper.setProps({
            fileAccept: 'application/pdf',
            maxFileSize: 2000,
            useFileData: true,
        });

        fileInputValue = 'dummy.pdf';
        fileInputFilesGet.mockReturnValue([
            {
                size: 1234,
                name: 'dummy.pdf',
                type: 'application/pdf',
            },
        ]);

        await fileInput.trigger('change');
        expect(wrapper.emitted('media-upload-add-file')[0][0]).toEqual([
            {
                size: 1234,
                name: 'dummy.pdf',
                type: 'application/pdf',
            },
        ]);
    });

    it('should emit media-upload-remove-image event when removing file', async () => {
        await wrapper.setProps({
            source: {
                fileName: 'test',
                fileExtension: 'jpg',
            },
        });

        expect(wrapper.find('.sw-media-upload-v2__file-headline').text()).toBe('test.jpg');

        const removeFileButton = wrapper.find('.sw-media-upload-v2__remove-icon');
        await removeFileButton.trigger('click');

        expect(wrapper.emitted('media-upload-remove-image')).toBeTruthy();
    });

    it('should show an indicator when the component requires files', async () => {
        await wrapper.setProps({
            label: 'some label',
            required: true,
        });

        expect(wrapper.find('.sw-media-upload-v2__label').classes()).toContain('is--required');
    });

    it('should handle file upload in single file mode', async () => {
        wrapper = await createWrapper({
            propsData: {
                allowMultiSelect: false,
                addFilesOnMultiselect: false,
                uploadTag: 'my-upload',
            },
        });
        wrapper.vm.mediaRepository.sync = jest.fn().mockResolvedValue({});

        await wrapper.vm.handleUpload([new File([''], 'foo.jpg'), new File([''], 'bar.gif')]);

        expect(wrapper.vm.mediaRepository.sync).toHaveBeenCalled();
    });

    it('should show a single preview in single mode', async () => {
        wrapper = await createWrapper({
            propsData: {
                uploadTag: 'my-upload',
                allowMultiSelect: false,
                addFilesOnMultiselect: false,
            },
        });

        await wrapper.vm.handleUpload([new File([''], 'foo.jpg')]);

        expect(Array.isArray(wrapper.vm.preview)).toBe(false);
    });

    it('should show multiple preview in multi mode', async () => {
        wrapper = await createWrapper();

        await wrapper.vm.handleUpload([new File([''], 'foo.jpg'), new File([''], 'bar.gif')]);

        expect(Array.isArray(wrapper.vm.preview)).toBe(true);
    });

    it('should check file type correct no matter in which sequence the accept types were set', async () => {
        const file = {
            name: 'dummy.pdf',
            type: 'application/pdf',
        };

        await wrapper.setProps({
            fileAccept: 'application/pdf, image/*',
        });

        let isTypeAccepted = wrapper.vm.checkFileType(file);
        expect(isTypeAccepted).toBeTruthy();

        await wrapper.setProps({
            fileAccept: 'image/*, application/pdf',
        });

        isTypeAccepted = wrapper.vm.checkFileType(file);
        expect(isTypeAccepted).toBeTruthy();
    });

    it('should upload a file when using the url upload feature', async () => {
        wrapper.vm.mediaRepository.save = jest.fn();
        wrapper.vm.mediaService.addUpload = jest.fn();

        await wrapper.setData({
            isUploadUrlFeatureEnabled: true,
        });

        const contextButton = await wrapper.find('.sw-media-upload-v2__switch-mode');
        await contextButton.trigger('click');

        await flushPromises();

        // enable uploads via url
        const contextMenuItem = wrapper.find('.sw-media-upload-v2__button-url-upload');
        await contextMenuItem.trigger('click');
        await flushPromises();

        const urlInput = wrapper.find('#sw-field--url');
        await urlInput.setValue('https://example.com/image.jpg');

        const submitUrlUploadButton = wrapper.find('.sw-media-url-form__submit-button');
        expect(submitUrlUploadButton.attributes().disabled).toBeUndefined();

        await submitUrlUploadButton.trigger('click');

        expect(wrapper.vm.mediaRepository.save).toHaveBeenCalled();
        expect(wrapper.vm.mediaService.addUpload).toHaveBeenCalled();
    });

    it('should call extension check', async () => {
        const file = {
            name: 'dummy.pdf',
            type: 'application/pdf',
        };

        await wrapper.setProps({
            extensionAccept: 'pdf',
            fileAccept: '*/*',
        });

        let isFileAccepted = wrapper.vm.checkFileType(file);
        expect(isFileAccepted).toBe(true);

        await wrapper.setProps({
            fileAccept: 'image/*, application/pdf',
        });

        isFileAccepted = wrapper.vm.checkFileType(file);
        expect(isFileAccepted).toBe(true);
    });

    it('should pass extension mime types to the extension check', async () => {
        const file = {
            name: 'book.epub',
            type: 'application/epub+zip',
        };
        const extensionMimeTypesByExtension = {
            epub: ['application/epub+zip'],
        };
        const checkByExtension = jest.fn().mockReturnValue(true);
        wrapper.vm.fileValidationService.checkByExtension = checkByExtension;

        await wrapper.setProps({
            extensionAccept: 'epub',
            extensionMimeTypesByExtension,
            fileAccept: '*/*',
        });

        const isFileAccepted = wrapper.vm.checkFileType(file);

        expect(isFileAccepted).toBe(true);
        expect(checkByExtension).toHaveBeenCalledWith(file, 'epub', null, extensionMimeTypesByExtension);
    });

    it('should reject uploads when no fileAccept or extensionAccept is defined', async () => {
        const file = {
            name: 'dummy.pdf',
            type: 'application/pdf',
        };

        await wrapper.setProps({
            extensionAccept: null,
            fileAccept: null,
        });

        const isFileAccepted = wrapper.vm.checkFileType(file);
        expect(isFileAccepted).toBe(false);
    });

    it('should override file when call extension check in case file does not belong to `File`', async () => {
        const media = new Shopware.Data.EntityCollection(
            '/media',
            'media',
            null,
            null,
            [
                {
                    id: '123',
                    fileName: 'media',
                    mimeType: 'application/pdf',
                },
            ],
            1,
            null,
        );

        const file = media.first();

        await wrapper.setProps({
            fileAccept: 'image/*, application/pdf',
        });

        await wrapper.vm.checkFileType(file);

        expect(file).toEqual({
            id: '123',
            fileName: 'media',
            mimeType: 'application/pdf',
            type: 'application/pdf',
            name: 'media',
        });
    });

    describe('pending upload cleanup', () => {
        beforeEach(() => {
            // Defaults so the teardown cleanup has a repository to call; deletion tests override these.
            wrapper.vm.mediaRepository.search = jest.fn().mockResolvedValue([]);
            wrapper.vm.mediaRepository.syncDeleted = jest.fn().mockResolvedValue({});
        });

        it('tracks synced media entities as pending until the upload finishes', async () => {
            wrapper.vm.mediaRepository.create = jest
                .fn()
                .mockReturnValueOnce({ id: 'media-1' })
                .mockReturnValueOnce({ id: 'media-2' });
            wrapper.vm.mediaRepository.sync = jest.fn().mockResolvedValue({});

            await wrapper.vm.handleUpload([new File([''], 'foo.jpg'), new File([''], 'bar.gif')]);

            expect(Array.from(wrapper.vm.pendingUploadMediaIds)).toEqual(['media-1', 'media-2']);
        });

        it('clears a media id from the pending set on finish but keeps it on fail', async () => {
            wrapper.vm.createNotificationError = jest.fn();
            wrapper.vm.onRemoveMediaItem = jest.fn();

            wrapper.vm.pendingUploadMediaIds.add('media-1');
            wrapper.vm.pendingUploadMediaIds.add('media-2');

            wrapper.vm.handleMediaServiceUploadEvent({
                action: 'media-upload-finish',
                payload: { targetId: 'media-1' },
            });
            expect(wrapper.vm.pendingUploadMediaIds.has('media-1')).toBe(false);

            wrapper.vm.handleMediaServiceUploadEvent({
                action: 'media-upload-fail',
                payload: { targetId: 'media-2' },
            });
            expect(wrapper.vm.pendingUploadMediaIds.has('media-2')).toBe(true);
        });

        /**
         * The duplicate dialog hung after Replace file because the failed upload's media was deleted on unmount.
         * @regression
         * @see https://github.com/shopware/shopware/issues/23048
         */
        it('leaves the media of a duplicated file name to the duplicate dialog', async () => {
            repositoryFactoryMock.create = () => ({ id: 'media-1' });
            repositoryFactoryMock.search = jest.fn().mockResolvedValue([{ id: 'media-1', hasFile: false }]);

            fileInputFilesGet.mockReturnValue([new File([''], 'foo.jpg')]);
            await fileInput.trigger('change');
            await flushPromises();

            const [[, handleMediaServiceUploadEvent]] = mediaServiceMock.addListener.mock.calls;
            handleMediaServiceUploadEvent({
                action: 'media-upload-fail',
                payload: {
                    targetId: 'media-1',
                    error: { response: { data: { errors: [{ code: 'CONTENT__MEDIA_DUPLICATED_FILE_NAME' }] } } },
                },
            });

            wrapper.unmount();
            await flushPromises();

            expect(repositoryFactoryMock.syncDeleted).not.toHaveBeenCalled();
        });

        /**
         * Abandoned uploads left empty media entities in the media manager.
         * @regression
         * @see https://github.com/shopware/shopware/issues/17640
         */
        it('deletes empty pending media but keeps media that already has a file', async () => {
            const { mediaRepository, pendingUploadMediaIds, cleanupOrphanedMedia } = wrapper.vm;
            mediaRepository.search = jest.fn().mockResolvedValue([
                { id: 'media-1', hasFile: false },
                { id: 'media-2', hasFile: true },
                { id: 'media-3', hasFile: false },
            ]);
            mediaRepository.syncDeleted = jest.fn().mockResolvedValue({});

            ['media-1', 'media-2', 'media-3'].forEach((id) => pendingUploadMediaIds.add(id));

            cleanupOrphanedMedia();
            await flushPromises();

            expect(mediaRepository.search).toHaveBeenCalledTimes(1);
            expect(mediaRepository.search.mock.calls[0][0].ids).toEqual(['media-1', 'media-2', 'media-3']);
            expect(mediaRepository.syncDeleted).toHaveBeenCalledTimes(1);
            expect(mediaRepository.syncDeleted).toHaveBeenCalledWith(['media-1', 'media-3'], expect.anything());
            expect(pendingUploadMediaIds.size).toBe(0);
        });

        it('does not delete anything when every pending media already has a file', async () => {
            const { mediaRepository, pendingUploadMediaIds, cleanupOrphanedMedia } = wrapper.vm;
            mediaRepository.search = jest.fn().mockResolvedValue([{ id: 'media-1', hasFile: true }]);
            mediaRepository.syncDeleted = jest.fn().mockResolvedValue({});

            pendingUploadMediaIds.add('media-1');

            cleanupOrphanedMedia();
            await flushPromises();

            expect(mediaRepository.syncDeleted).not.toHaveBeenCalled();
        });

        /**
         * Abandoned uploads left empty media entities in the media manager.
         * @regression
         * @see https://github.com/shopware/shopware/issues/17640
         */
        it('cleans up abandoned empty media on unmount', async () => {
            const syncDeletedMock = jest.fn().mockResolvedValue({});
            wrapper.vm.mediaRepository.search = jest.fn().mockResolvedValue([{ id: 'media-1', hasFile: false }]);
            wrapper.vm.mediaRepository.syncDeleted = syncDeletedMock;

            wrapper.vm.pendingUploadMediaIds.add('media-1');

            wrapper.unmount();
            await flushPromises();

            expect(syncDeletedMock).toHaveBeenCalledWith(['media-1'], expect.anything());
        });
    });

    /**
     * A hard-coded id made every second upload on one page invalid HTML.
     * @regression
     * @see https://github.com/shopware/shopware/issues/761
     */
    it('does not set a fixed id on the file input', async () => {
        expect(wrapper.find('input[type="file"]').attributes('id')).toBeUndefined();
    });
});
