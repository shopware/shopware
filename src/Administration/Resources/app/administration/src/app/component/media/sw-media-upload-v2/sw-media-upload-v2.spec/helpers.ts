/**
 * @sw-package discovery
 */
import { mount, type VueWrapper } from '@vue/test-utils';
import fileValidationService from 'src/app/service/file-validation.service';

const wrappers: VueWrapper[] = [];

/** @private */
export function cleanupWrappers(): void {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
}

/**
 * Mounts the upload with the real preview, so a spec sees what the preview box renders for a file.
 *
 * @private
 */
export async function createWrapper(props: Record<string, unknown> = {}): Promise<VueWrapper> {
    const previewComponent: unknown = await wrapTestComponent('sw-media-preview-v2', { sync: true });
    const wrapper = mount(await wrapTestComponent('sw-media-upload-v2', { sync: true }), {
        props: {
            uploadTag: 'my-upload',
            allowMultiSelect: false,
            ...props,
        },
        global: {
            renderStubDefaultSlot: true,
            directives: {
                droppable: {},
            },
            stubs: {
                'sw-media-preview-v2': previewComponent,
                'sw-context-button': true,
                'sw-context-menu-item': true,
                'sw-media-url-form': true,
            },
            provide: {
                fileValidationService: fileValidationService(),
                mediaPresignedUploadService: {},
                repositoryFactory: {
                    create: () => ({
                        get: () => Promise.resolve(null),
                    }),
                },
                mediaService: {
                    addListener: () => {},
                    removeByTag: () => {},
                    removeListener: () => {},
                },
            },
        },
    });
    wrappers.push(wrapper);
    await flushPromises();

    return wrapper;
}
