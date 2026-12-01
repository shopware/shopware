import { mount } from '@vue/test-utils';

/**
 * @sw-package inventory
 * @returns {Promise<Wrapper<Vue>>}
 */
async function createWrapper() {
    return mount(await wrapTestComponent('sw-bulk-edit-product-media', { sync: true }), {
        global: {
            stubs: {
                'sw-bulk-edit-product-media-form': true,
                'sw-media-modal-v2': true,
            },
            provide: {
                mediaDefaultFolderService: {
                    getDefaultFolderId: () => Promise.resolve('default-folder-id'),
                },
                repositoryFactory: {
                    create: () => {
                        return {
                            create: () => {
                                return {};
                            },
                            search: () => {
                                return Promise.resolve({
                                    first: () => null,
                                });
                            },
                        };
                    },
                },
            },
        },
        props: {
            disabled: false,
        },
    });
}

describe('sw-bulk-edit-product-media', () => {
    let wrapper;

    beforeEach(async () => {
        wrapper = await createWrapper();

        await flushPromises();
    });

    it('should be disabled correctly', async () => {
        await wrapper.setProps({ disabled: true });
        expect(wrapper.find('sw-bulk-edit-product-media-form-stub').attributes().disabled).toBeTruthy();

        await wrapper.setProps({ disabled: false });
        expect(wrapper.find('sw-bulk-edit-product-media-form-stub').attributes().disabled).toBeUndefined();
    });

    it('should set sequential positions when adding media', async () => {
        const media = [];
        media.add = (item) => media.push(item);
        Shopware.Store.get('swProductDetail').product = {
            media,
            getEntityName: () => 'product',
        };

        await wrapper.find('sw-bulk-edit-product-media-form-stub').vm.$emit('media-open');
        await flushPromises();

        await wrapper.findComponent('sw-media-modal-v2-stub').vm.$emit('media-modal-selection-change', [
            { id: 'media-1', url: 'url-1' },
            { id: 'media-2', url: 'url-2' },
        ]);
        await flushPromises();

        expect(media.map(({ position }) => position)).toEqual([
            0,
            1,
        ]);
    });
});
