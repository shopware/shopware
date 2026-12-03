/**
 * @sw-package framework
 */

import { mount } from '@vue/test-utils';
import detectAiOrigin from 'src/core/helper/ai-origin.helper';

jest.mock('src/core/helper/ai-origin.helper', () => jest.fn(() => Promise.resolve(null)));

const uploadTaskMock = {
    running: false,
    src: File,
    uploadTag: 'upload-tag-sw-media-index',
    targetId: 'aaaef50651e04f59bbc9c309b5110e23',
    fileName: 'my-demo-image',
    extension: 'jpg',
    error: null,
    successAmount: 0,
    failureAmount: 1,
    totalAmount: 1,
};

describe('components/utils/sw-duplicated-media-v2', () => {
    let wrapper;
    let uploads = {};
    let mediaRepositoryMock;
    let mediaServiceMock;
    let mediaPresignedUploadServiceMock;

    beforeEach(async () => {
        uploads = {};
        mediaRepositoryMock = {
            search: () => Promise.resolve([{ id: 'foo' }]),
            searchIds: () => Promise.resolve({ total: 1, data: ['foo'] }),
            get: () =>
                Promise.resolve({
                    id: 'foo',
                    hasFile: true,
                }),
            delete: jest.fn(() => Promise.resolve()),
        };
        mediaServiceMock = {
            $listeners: {},
            addDefaultListener: jest.fn(),
            removeDefaultListener: jest.fn(),
            runUploads: jest.fn(),
            addUpload: (tag, uploadTask) => {
                if (!uploads[tag]) uploads[tag] = [];

                uploads[tag].push(uploadTask);
            },
            provideName: async (fileName) => {
                return { fileName: `${fileName}_(2)` };
            },
            keepFile: jest.fn(),
        };
        mediaPresignedUploadServiceMock = {
            prepareUpload: jest.fn(),
            getImageDimensions: jest.fn(() => Promise.resolve(null)),
            uploadToPresignedUrl: jest.fn(),
            finalizeUpload: jest.fn(),
        };
        wrapper = mount(await wrapTestComponent('sw-duplicated-media-v2', { sync: true }), {
            global: {
                provide: {
                    shortcutService: {
                        startEventListener() {},
                        stopEventListener() {},
                    },
                    repositoryFactory: {
                        create: () => mediaRepositoryMock,
                    },
                    mediaPresignedUploadService: mediaPresignedUploadServiceMock,
                    mediaService: mediaServiceMock,
                },
                stubs: {
                    'sw-modal': {
                        template: `
                            <div class="sw-modal">
                                <slot name="modal-header">
                                    <slot name="modal-title"></slot>
                                </slot>
                                <slot name="modal-body">
                                     <slot></slot>
                                </slot>
                                <slot name="modal-footer">
                                </slot>
                            </div>
                        `,
                    },
                    'sw-container': true,
                    'sw-media-preview-v2': true,
                    'sw-radio-field': await wrapTestComponent('sw-radio-field'),
                    'sw-base-field': await wrapTestComponent('sw-base-field'),
                    'sw-field-error': true,
                    'sw-media-media-item': true,
                    'sw-checkbox-field': true,
                    'router-link': true,
                    'sw-loader': true,
                    'sw-help-text': true,
                    'sw-inheritance-switch': true,
                    'sw-ai-copilot-badge': true,
                },
            },
        });
    });

    it('should upload the renamed file', async () => {
        await wrapper.vm.renameFile(uploadTaskMock);

        const matchingUploadTask = uploads[uploadTaskMock.uploadTag].find((upload) => {
            return upload.targetId === uploadTaskMock.targetId;
        });

        expect(matchingUploadTask.fileName).toBe(`${uploadTaskMock.fileName}_(2)`);
        expect(wrapper.vm.mediaService.runUploads).toHaveBeenCalledWith('upload-tag-sw-media-index');
    });

    it('should keep the existing file', async () => {
        wrapper.vm.defaultOption = 'Keep';
        await wrapper.setData({ failedUploadTasks: [uploadTaskMock] });

        await wrapper.vm.solveDuplicate();
        await flushPromises();

        const expectedTask = { ...uploadTaskMock, ...{ targetId: 'foo' } };

        expect(wrapper.vm.mediaService.keepFile).toHaveBeenCalledWith(expectedTask.uploadTag, expectedTask);
    });

    it('should replace the file on the server with the local file', async () => {
        wrapper.vm.defaultOption = 'Replace';
        await wrapper.setData({ failedUploadTasks: [uploadTaskMock] });
        await flushPromises();

        const radio = wrapper.find('input[type="radio"]');
        await radio.setValue('checked');

        const replaceButton = wrapper.find('.sw-duplicated-media-v2__upload');
        await replaceButton.trigger('click');

        expect(wrapper.vm.mediaService.runUploads).toHaveBeenCalledWith('upload-tag-sw-media-index');
    });

    /** @characterization */
    it('sends the AI origin of the local file with a presigned replacement', async () => {
        Shopware.Store.get('context').app.config.settings = { presignedUploadSupported: true };
        detectAiOrigin.mockResolvedValueOnce('ai_generated');
        mediaServiceMock.getListenerForTag = () => [];
        mediaPresignedUploadServiceMock.prepareUpload.mockResolvedValue({
            mediaId: 'foo',
            url: 'https://s3/upload',
            path: 'p',
        });
        const file = new File(['image'], 'my-demo-image.jpg', { type: 'image/jpeg' });
        await wrapper.setData({ failedUploadTasks: [{ ...uploadTaskMock, src: file }] });
        await flushPromises();

        await wrapper.find('input[type="radio"]').setValue('checked');
        await wrapper.find('.sw-duplicated-media-v2__upload').trigger('click');
        await flushPromises();

        expect(detectAiOrigin).toHaveBeenCalledWith(file);
        expect(mediaPresignedUploadServiceMock.finalizeUpload).toHaveBeenCalledWith(
            'foo',
            expect.objectContaining({ aiOrigin: 'ai_generated' }),
        );
        Shopware.Store.get('context').app.config.settings = { presignedUploadSupported: false };
    });

    it.each([
        { listeners: [], deleted: true },
        { listeners: [jest.fn()], deleted: false },
    ])(
        'deletes the empty media of a failed rename upload only without an upload listener',
        async ({ listeners, deleted }) => {
            // The media field popover was closed, so its sw-upload-listener is no longer registered.
            mediaServiceMock.$listeners[uploadTaskMock.uploadTag] = listeners;
            mediaRepositoryMock.get = () => Promise.resolve({ id: uploadTaskMock.targetId, hasFile: false });

            const [[handleMediaServiceUploadEvent]] = mediaServiceMock.addDefaultListener.mock.calls;
            handleMediaServiceUploadEvent({
                action: 'media-upload-fail',
                payload: {
                    ...uploadTaskMock,
                    error: { response: { data: { errors: [{ code: 'CONTENT__MEDIA_DUPLICATED_FILE_NAME' }] } } },
                },
            });
            await flushPromises();

            await wrapper.findAll('input[type="radio"]').at(1).setValue('checked');
            await wrapper.find('.sw-duplicated-media-v2__upload').trigger('click');
            await flushPromises();

            expect(mediaServiceMock.runUploads).toHaveBeenCalledWith(uploadTaskMock.uploadTag);
            expect(mediaRepositoryMock.delete).toHaveBeenCalledTimes(deleted ? 1 : 0);
        },
    );
});
