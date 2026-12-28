/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';

describe('src/app/component/media/sw-media-compact-upload-v2', () => {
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
                            enableUrlFeature: false,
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

        wrapper = mount(
            await wrapTestComponent('sw-media-compact-upload-v2', {
                sync: true,
            }),
            {
                props: {
                    uploadTag: 'my-upload',
                },
                global: {
                    renderStubDefaultSlot: true,
                    stubs: {
                        'sw-context-button': true,
                        'sw-context-menu-item': true,
                        'sw-media-url-form': true,
                        'sw-media-preview-v2': true,
                        'sw-context-menu-divider': true,
                        'sw-button-group': true,
                        'sw-media-modal-v2': true,
                    },
                    provide: {
                        mediaPresignedUploadService: {
                            prepareUpload: jest.fn(),
                            uploadToPresignedUrl: jest.fn(),
                            finalizeUpload: jest.fn(),
                        },
                        repositoryFactory: {},
                        mediaService: {
                            addListener: () => {},
                            removeByTag: () => {},
                            removeListener: () => {},
                        },
                        fileValidationService: {},
                    },
                    directives: {
                        droppable: true,
                    },
                },
            },
        );
    });

    it('should contain the default accept value', async () => {
        const fileInput = wrapper.find('.sw-media-upload-v2__file-input');

        expect(fileInput.attributes().accept).toBe('image/*');
    });

    it('should contain "application/pdf" value', async () => {
        await wrapper.setProps({
            fileAccept: 'application/pdf',
        });
        const fileInput = wrapper.find('.sw-media-upload-v2__file-input');

        expect(fileInput.attributes().accept).toBe('application/pdf');
    });

    it('should contain url upload form when input type is url-upload', async () => {
        await wrapper.setData({
            inputType: 'file-upload',
        });

        let urlForm = wrapper.find('.sw-media-upload-v2__url-form');
        let uploadBtn = wrapper.find('.sw-media-upload-v2__button.upload');

        expect(urlForm.exists()).toBeFalsy();
        expect(uploadBtn.exists()).toBeTruthy();

        await wrapper.setData({
            inputType: 'url-upload',
        });

        urlForm = wrapper.find('.sw-media-upload-v2__url-form');
        uploadBtn = wrapper.find('.sw-media-upload-v2__button.upload');

        expect(urlForm.exists()).toBeTruthy();
        expect(uploadBtn.exists()).toBeFalsy();
    });

    it('should return a preview if sourceMultiSelect is true', async () => {
        await wrapper.setProps({
            allowMultiSelect: true,
            sourceMultiselect: [
                {
                    id: '1',
                    fileName: 'example',
                    fileExtension: 'jpg',
                },
            ],
        });

        await flushPromises();

        expect(wrapper.vm.mediaPreview).toEqual([
            {
                id: '1',
                fileName: 'example',
                fileExtension: 'jpg',
            },
        ]);
    });

    it('should show a fallback if sourceMultiSelect is null', async () => {
        await wrapper.setProps({
            allowMultiSelect: true,
            sourceMultiselect: null,
        });

        await flushPromises();

        expect(wrapper.vm.mediaPreview).toBeNull();
    });

    it('should show a preview in single mode when a file has been provided', async () => {
        await wrapper.setProps({
            allowMultiSelect: false,
            source: {
                fileName: 'example',
                fileExtension: 'jpg',
            },
        });

        expect(wrapper.vm.mediaPreview).toEqual({
            fileName: 'example',
            fileExtension: 'jpg',
        });
    });

    it('should show a fallback in single mode when no file has been provided', async () => {
        await wrapper.setProps({
            allowMultiSelect: false,
            source: null,
        });

        expect(wrapper.vm.mediaPreview).toBeNull();
    });

    it('should emit event `selection-change` event when the modal is closed', () => {
        wrapper.vm.onModalClosed([
            {
                id: '1',
                fileName: 'hello-world',
                fileExtension: 'gif',
            },
        ]);

        const events = wrapper.emitted('selection-change');

        expect(events).toHaveLength(1);
        expect(events.at(0)).toEqual([
            [
                {
                    id: '1',
                    fileName: 'hello-world',
                    fileExtension: 'gif',
                },
            ],
            'my-upload',
        ]);
    });

    it('should return correct file name when using the File object', () => {
        const file = new File([''], 'example.jpg');

        const name = wrapper.vm.getFileName(file);

        expect(name).toBe('example.jpg');
    });

    it('should return correct file name when using media object from the database', () => {
        const name = wrapper.vm.getFileName({
            fileName: 'example',
            fileExtension: 'jpg',
        });

        expect(name).toBe('example.jpg');
    });

    it('should render optional remove button label when corresponding prop is passed', async () => {
        await wrapper.setProps({
            allowMultiSelect: true,
            sourceMultiselect: [
                {
                    id: '1',
                    fileName: 'example',
                    fileExtension: 'jpg',
                },
            ],
        });

        const removeButton = wrapper.find('.sw-media-upload-v2__delete-item-button');
        expect(removeButton.text()).toBe('global.default.remove');

        await wrapper.setProps({
            removeButtonLabel: 'test',
        });
        expect(removeButton.text()).toBe('test');
    });

    it('should disable deletion option in context menu when the disableDeletion is enabled and multiselect source length is lower or equal 1', async () => {
        await wrapper.setProps({
            allowMultiSelect: true,
            disableDeletionForLastItem: {
                value: true,
                helpText: 'example',
            },
            sourceMultiselect: [
                {
                    fileName: 'example',
                    fileExtension: 'jpg',
                },
            ],
        });

        expect(wrapper.find('.sw-context-menu-item__buttonRemove').attributes('disabled')).toBeTruthy();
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
