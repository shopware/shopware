import { mount } from '@vue/test-utils';
import EntityCollection from 'src/core/data/entity-collection.data';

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

    it('should assign sequential positions to added media', async () => {
        Shopware.Store.get('swProductDetail').product = {
            getEntityName: () => 'product',
            media: new EntityCollection('/product-media', 'product_media', null, { isShopwareContext: true }, [], 0, null),
        };

        await wrapper.findComponent({ name: 'sw-bulk-edit-product-media-form' }).trigger('media-open');
        wrapper.findComponent({ name: 'sw-media-modal-v2' }).vm.$emit('media-modal-selection-change', [
            { id: 'media-1', url: 'url-1' },
            { id: 'media-2', url: 'url-2' },
            { id: 'media-3', url: 'url-3' },
        ]);
        await flushPromises();

        const { media } = Shopware.Store.get('swProductDetail').product;
        expect(Array.from(media, ({ position }) => position)).toEqual([0, 1, 2]);
    });
});
