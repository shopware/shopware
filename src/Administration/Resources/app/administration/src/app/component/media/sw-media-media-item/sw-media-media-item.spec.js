/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';

async function createWrapper(mediaServiceFunctions = {}, props = {}) {
    return mount(await wrapTestComponent('sw-media-media-item', { sync: true }), {
        global: {
            provide: {
                mediaService: {
                    renameMedia: () => Promise.resolve(),
                    ...mediaServiceFunctions,
                },
            },
            stubs: {
                'sw-media-base-item': {
                    props: {
                        allowMultiSelect: {
                            type: Boolean,
                            required: false,
                            default: true,
                        },
                        item: {
                            type: Object,
                            required: true,
                        },
                        allowEdit: {
                            type: Boolean,
                            required: false,
                            default: true,
                        },
                        allowDelete: {
                            type: Boolean,
                            required: false,
                            default: true,
                        },
                    },
                    template: `
                    <div class="sw-media-base-item">
                        <slot name="preview" v-bind="{ item }"></slot>
                        <slot name="metadata" v-bind="{ item }"></slot>
                        <slot name="context-menu" v-bind="{ item, allowEdit, allowDelete }"></slot>
                        <slot></slot>
                    </div>`,
                },
                'sw-media-preview-v2': true,
                'sw-text-field': true,
                'mt-text-field': true,
                'sw-context-menu-item': true,
                'sw-media-modal-replace': true,
                'sw-media-modal-delete': true,
                'sw-media-modal-move': true,
                'sw-media-modal-v2': true,
                'sw-app-action-button': true,
                'sw-extension-icon': true,
                'mt-icon': true,
                'sw-time-ago': true,
            },
        },
        props: {
            item: {
                url: 'https://example.com/Test.png',
                fileName: 'Test.png',
                fileExtension: 'png',
                fileSize: 12345,
                mimeType: 'image/png',
                id: 'media-id',
                hasFile: true,
                private: false,
                ...props.item,
            },
            ...props,
        },
    });
}

describe('components/media/sw-media-media-item', () => {
    beforeEach(() => {
        Shopware.Store.get('actionButtons').buttons = [];
    });

    /**
     * Renamed media kept its old URL, so downloading it failed.
     * @regression
     * @see https://github.com/shopware/shopware/issues/12148
     */
    it('should update item with repository data after successful rename', async () => {
        global.activeAclRoles = ['media.editor'];

        const updatedItem = {
            id: 'media-id',
            fileName: 'new file name',
            url: 'https://example.com/new-file-name.png',
        };

        const getMock = jest.fn().mockResolvedValue(updatedItem);
        jest.spyOn(Shopware.Service('repositoryFactory'), 'create').mockReturnValue({ get: getMock });

        const wrapper = await createWrapper();
        wrapper.vm.createNotificationSuccess = jest.fn();

        const item = { id: 'media-id', isLoading: false };
        await wrapper.vm.onChangeName('new file name', item, () => {});

        expect(getMock).toHaveBeenCalledWith('media-id');
        expect(item.fileName).toBe('new file name');
        expect(item.url).toBe('https://example.com/new-file-name.png');
        expect(wrapper.vm.createNotificationSuccess).toHaveBeenCalledWith({
            message: 'global.sw-media-media-item.notification.renamingSuccess.message',
        });
    });

    it('should throw error if new file name is too long', async () => {
        global.activeAclRoles = ['media.editor'];
        const error = {
            status: 400,
            code: 'CONTENT__MEDIA_FILE_NAME_IS_TOO_LONG',
            meta: {
                parameters: {
                    length: 255,
                },
            },
        };

        const wrapper = await createWrapper({
            renameMedia: () =>
                Promise.reject({
                    response: {
                        data: {
                            errors: [error],
                        },
                    },
                }),
        });

        wrapper.vm.createNotificationError = jest.fn();

        await flushPromises();
        await wrapper.vm.onChangeName(
            'new file name',
            {
                isLoading: false,
            },
            () => {},
        );

        expect(wrapper.vm.createNotificationError).toHaveBeenCalledWith({
            message: 'global.sw-media-media-item.notification.fileNameTooLong.message',
        });
    });

    it('should throw general renaming error as fallback', async () => {
        global.activeAclRoles = ['media.editor'];
        const error = {
            status: 400,
            code: 'CONTENT__MEDIA_FILE_FOO_BAR',
        };

        const wrapper = await createWrapper({
            renameMedia: () =>
                Promise.reject({
                    response: {
                        data: {
                            errors: [error],
                        },
                    },
                }),
        });

        wrapper.vm.createNotificationError = jest.fn();

        await flushPromises();
        await wrapper.vm.onChangeName(
            'new file name',
            {
                isLoading: false,
            },
            () => {},
        );

        expect(wrapper.vm.createNotificationError).toHaveBeenCalledWith({
            message: 'global.sw-media-media-item.notification.renamingError.message',
        });
    });

    it('onBlur doesnt update the entity if the value did not change', async () => {
        const wrapper = await createWrapper();
        const item = {
            fileName: 'Test.png',
            hasFile: true,
            private: false,
        };
        const event = { target: { value: item.fileName } };

        wrapper.vm.onChangeName = jest.fn();

        wrapper.vm.onBlur(event, item, () => {});
        expect(wrapper.vm.onChangeName).not.toHaveBeenCalled();
    });

    it('change handler is called if the folder name has changed on blur', async () => {
        const wrapper = await createWrapper();
        const item = {
            fileName: 'Test.png',
            hasFile: true,
            private: false,
        };
        const event = { target: { value: `${item.fileName} Test` } };

        wrapper.vm.onChangeName = jest.fn();

        wrapper.vm.onBlur(event, item, () => {});
        expect(wrapper.vm.onChangeName).toHaveBeenCalled();
    });

    it('onChangeName rejects invalid names', async () => {
        const wrapper = await createWrapper();
        const item = {
            fileName: 'Test.png',
            hasFile: true,
            private: false,
        };

        wrapper.vm.rejectRenaming = jest.fn();

        const emptyName = { target: { value: '' } };
        wrapper.vm.onBlur(emptyName, item, () => {});
        expect(wrapper.vm.rejectRenaming).toHaveBeenCalled();
    });

    /** @characterization */
    it('should mark videos with captions and name their languages, the default first', async () => {
        Shopware.Store.get('session').currentLocale = 'en-GB';

        const wrapper = await createWrapper(
            {},
            {
                item: {
                    mimeType: 'video/mp4',
                    metaData: {
                        video: {
                            captions: [
                                { mediaId: 'en-file', language: 'en', label: null, default: false },
                                { mediaId: 'de-file', language: 'de', label: 'Deutsch', default: true },
                            ],
                        },
                    },
                },
            },
        );

        const mark = wrapper.find('.sw-media-media-item__caption-mark');

        expect(mark.text()).toBe('CC');
        expect(mark.attributes('aria-label')).toBe('global.sw-media-media-item.tooltipCaptions');
    });

    /**
     * The list view has no room for the mark on the preview, so it stands next to the file size.
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23622#discussion_r4785060630
     */
    it('should repeat the caption mark in the meta data the list view shows', async () => {
        const wrapper = await createWrapper(
            {},
            {
                item: {
                    mimeType: 'video/mp4',
                    fileSize: 1024,
                    metaData: { video: { captions: [{ mediaId: 'en-file', language: 'en', label: null, default: false }] } },
                },
            },
        );

        const mark = wrapper.find('.sw-media-media-item__metadata .sw-media-media-item__caption-mark.is--inline');

        expect(mark.text()).toBe('CC');
        expect(mark.attributes('aria-label')).toBe('global.sw-media-media-item.tooltipCaptions');
    });

    /** @characterization */
    it('should not mark media without captions', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.find('.sw-media-media-item__caption-mark').exists()).toBe(false);
    });

    it('should show action button from apps', async () => {
        Shopware.Store.get('actionButtons').add({
            name: 'media-button',
            entity: 'media',
            view: 'item',
            label: 'Navigate to app',
        });

        const wrapper = await createWrapper();
        const actionButton = wrapper.find('sw-app-action-button-stub');
        expect(actionButton.exists()).toBeTruthy();
    });

    it('should not show action button from apps if the file type is not supported', async () => {
        Shopware.Store.get('actionButtons').add({
            name: 'media-button',
            entity: 'media',
            view: 'item',
            label: 'Navigate to app',
            fileTypes: ['pdf'], // our test item has type .png
        });

        const wrapper = await createWrapper();
        const actionButton = wrapper.find('sw-app-action-button-stub');
        expect(actionButton.exists()).toBeFalsy();
    });

    it('should call the action button method', async () => {
        const actionButtonMethod = jest.fn();
        const action = {
            name: 'media-button',
            entity: 'media',
            view: 'item',
            label: 'Navigate to app',
            callback: actionButtonMethod,
        };

        Shopware.Store.get('actionButtons').add(action);

        const wrapper = await createWrapper();
        const actionButton = wrapper.findComponent('sw-app-action-button-stub');

        await actionButton.vm.$emit('run-app-action', action);

        expect(actionButtonMethod).toHaveBeenCalledWith({
            fileName: 'Test.png',
            id: 'media-id',
            url: 'https://example.com/Test.png',
            mimeType: 'image/png',
            fileSize: 12345,
        });
    });
});
