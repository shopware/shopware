/* eslint-disable sw-test-rules/test-file-max-lines-warning */

/**
 * @sw-package inventory
 */

import { mount } from '@vue/test-utils';
import { deprecations } from 'test/_helper_/deprecations';
import EntityCollection from 'src/core/data/entity-collection.data';
import { nextTick } from 'vue';

async function createWrapper() {
    return mount(await wrapTestComponent('sw-product-detail-base', { sync: true }), {
        global: {
            stubs: {
                'sw-page': {
                    template: `
                    <div class="sw-page">
                        <slot name="smart-bar-actions"></slot>
                        <slot name="content">CONTENT</slot>
                        <slot></slot>
                    </div>`,
                },
                'sw-product-detail-base__review-card': true,
                'sw-data-grid': {
                    props: ['dataSource'],
                    template: `
                    <div>
                        <template v-for="item in dataSource">
                            <slot name="actions" v-bind="{ item }"></slot>
                        </template>
                    </div>`,
                },
                'sw-product-category-form': true,
                'sw-product-deliverability-form': true,
                'sw-product-deliverability-downloadable-form': true,
                'sw-product-download-form': {
                    name: 'sw-product-download-form',
                    props: ['required'],
                    template: '<div class="sw-product-download-form-stub"></div>',
                },
                'sw-product-price-form': true,
                'sw-product-basic-form': await wrapTestComponent('sw-product-basic-form', { sync: true }),
                'sw-product-feature-set-form': true,
                'sw-product-settings-form': true,
                'sw-inherit-wrapper': await wrapTestComponent('sw-inherit-wrapper', { sync: true }),
                'sw-inheritance-switch': await wrapTestComponent('sw-inheritance-switch', { sync: true }),
                'sw-empty-state': true,
                'mt-card': {
                    props: ['title'],
                    template: `
                        <div>
                            <div
                                v-if="title && !$slots.title"
                                class="mt-card__title"
                            >
                                {{ title }}
                            </div>
                            <slot></slot>
                            <slot name="title"></slot>
                            <slot name="grid"></slot>
                        </div>
                    `,
                },
                'sw-context-menu-item': true,
                'sw-media-modal-v2': true,
                'sw-container': true,
                'sw-text-editor': true,

                'sw-product-media-form': true,
                'sw-product-document-form': true,
                'sw-entity-single-select': true,
                'sw-help-text': true,
                'sw-text-field': true,
                'sw-select-field': true,
                'router-link': true,
                'sw-skeleton': true,
                'sw-extension-teaser-popover': true,
                'mt-text-editor': true,
            },
            mocks: {
                $route: {
                    name: 'sw.product.detail.base',
                    params: {
                        id: '1234',
                    },
                },
            },
            provide: {
                mediaDefaultFolderService: {
                    getDefaultFolderId: () => Promise.resolve('default-folder-id'),
                },
                repositoryFactory: {
                    create: () => ({
                        search: () =>
                            Promise.resolve({
                                first: () => {
                                    return {
                                        folder: {},
                                    };
                                },
                            }),
                        get: () => Promise.resolve({}),
                        searchIds: () =>
                            Promise.resolve({
                                data: [],
                            }),
                        create: () => ({ id: 'id' }),
                    }),
                },
            },
        },
    });
}

describe('src/module/sw-product/view/sw-product-detail-base', () => {
    beforeEach(() => {
        jest.restoreAllMocks();
        jest.spyOn(Shopware.Service('userConfigService'), 'search').mockResolvedValue({ data: {} });
        jest.spyOn(Shopware.Service('userConfigService'), 'upsert').mockResolvedValue();

        const store = Shopware.Store.get('swProductDetail');
        store.$reset();
        store.parentProduct = {
            media: [],
            reviews: [
                {
                    id: '1a2b3c',
                    entity: 'review',
                    customerId: 'd4c3b2a1',
                    productId: 'd4c3b2a1',
                    salesChannelId: 'd4c3b2a1',
                },
            ],
        };
        store.product = {
            id: 'productId',
            getEntityName: () => 'product',
            isNew: () => false,
            media: new EntityCollection('', '', {}, {}, []),
            coverId: null,
            reviews: [
                {
                    id: '1a2b3c',
                    entity: 'review',
                    customerId: 'd4c3b2a1',
                    productId: 'd4c3b2a1',
                    salesChannelId: 'd4c3b2a1',
                },
            ],
            purchasePrices: [
                {
                    currencyId: '1',
                    linked: true,
                    gross: 0,
                    net: 0,
                },
            ],
            price: [
                {
                    currencyId: '1',
                    linked: true,
                    gross: 100,
                    net: 84.034,
                },
            ],
        };
        if (!Shopware.Feature.isActive('v6.8.0.0')) {
            store.creationStates = 'is-physical';
        }
        store.creationType = 'physical';
    });

    /** @characterization */
    it('should not show files card for a physical product', async () => {
        const wrapper = await createWrapper();

        Shopware.Store.get('swProductDetail').product = {
            ...Shopware.Store.get('swProductDetail').product,
            type: 'physical',
        };

        await flushPromises();

        const cardElement = wrapper.find('.sw-product-detail-base__downloads');

        expect(cardElement.exists()).toBeFalsy();
    });

    /** @characterization */
    it('should show files card for a digital product', async () => {
        const wrapper = await createWrapper();

        Shopware.Store.get('swProductDetail').product = {
            ...Shopware.Store.get('swProductDetail').product,
            type: 'digital',
        };

        await flushPromises();

        expect(wrapper.find('.sw-product-detail-base__downloads').exists()).toBe(true);
    });

    // @deprecated tag:v6.8.0 - Test will be removed together with `productStates`.
    it.deprecated('v6.8.0.0')('should show files card when product states includes is-download', async () => {
        const wrapper = await createWrapper();

        Shopware.Store.get('swProductDetail').product = {
            ...Shopware.Store.get('swProductDetail').product,
            states: ['is-download'],
        };

        await flushPromises();

        expect(wrapper.find('.sw-product-detail-base__downloads').exists()).toBe(true);
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('shows the files card by the product type alone', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        expect(wrapper.find('.sw-product-detail-base__downloads').exists()).toBe(false);

        Shopware.Store.get('swProductDetail').product = {
            ...Shopware.Store.get('swProductDetail').product,
            type: 'digital',
        };
        await flushPromises();

        expect(wrapper.find('.sw-product-detail-base__downloads').exists()).toBe(true);
    });

    describe('core use of the deprecated productStates member', () => {
        afterEach(() => {
            Shopware.Component.getOverrideRegistry().delete('sw-product-detail-base');
        });

        /**
         * @deprecated tag:v6.8.0 - Test will be removed together with `productStates`.
         * @characterization
         */
        it.deprecated('v6.8.0.0')('shows the files card from an override of productStates', async () => {
            Shopware.Feature.silence('V6_8_0_0', () => {
                Shopware.Component.override('sw-product-detail-base', {
                    computed: {
                        productStates() {
                            return ['is-download'];
                        },
                    },
                });
            });

            const wrapper = await createWrapper();
            await flushPromises();

            expect(wrapper.find('.sw-product-detail-base__downloads').exists()).toBe(true);
            expect(deprecations).not.toHaveTriggered('sw-product-detail-base.productStates is deprecated');
        });
    });

    it('should render downloads card title as mt-card title', async () => {
        const wrapper = await createWrapper();

        Shopware.Store.get('swProductDetail').product = {
            ...Shopware.Store.get('swProductDetail').product,
            type: 'digital',
        };

        await flushPromises();

        const cardElement = wrapper.get('.sw-product-detail-base__downloads');
        const cardTitle = cardElement.get('.mt-card__title');

        expect(cardTitle.text()).toBe('sw-product.detailBase.cardTitleDownloads');
    });

    it('shows the missing-download error when external assignment is turned off without a file', async () => {
        const store = Shopware.Store.get('swProductDetail');
        store.product.type = 'digital';
        store.product.downloads = [];
        store.isDownloadExternallyManaged = true;

        const wrapper = await createWrapper();
        await flushPromises();

        wrapper.vm.onDownloadExternalManagementChange(false);

        expect(store.isDownloadExternallyManaged).toBe(false);

        const error = Shopware.Store.get('error').getApiError(Shopware.Store.get('swProductDetail').product, 'downloads');

        expect(error.code).toBe('SW_PRODUCT_DOWNLOADS_EXTERNAL_MANAGEMENT_REQUIRED');
        expect(error.detail).toBe('sw-product.detailBase.downloadsExternalManagementRequired');

        wrapper.vm.onDownloadExternalManagementChange(true);

        expect(
            Shopware.Store.get('error').getApiError(Shopware.Store.get('swProductDetail').product, 'downloads'),
        ).toBeNull();
    });

    it('keeps the external assignment choice when an existing product base view is reopened', async () => {
        const store = Shopware.Store.get('swProductDetail');
        store.product = {
            ...store.product,
            id: 'existing-product',
            type: 'digital',
            downloads: [],
        };
        store.isDownloadExternallyManaged = true;

        const firstView = await createWrapper();
        firstView.vm.onDownloadExternalManagementChange(false);
        firstView.unmount();

        const reopenedView = await createWrapper();

        expect(reopenedView.vm.isDownloadExternallyManaged).toBe(false);
    });

    it('keeps external assignment on with uploaded files', async () => {
        const store = Shopware.Store.get('swProductDetail');
        store.product = {
            ...store.product,
            id: 'existing-product',
            type: 'digital',
            downloads: [{ id: 'download-id' }],
        };
        store.isDownloadExternallyManaged = true;

        const wrapper = await createWrapper();
        await flushPromises();

        expect(wrapper.vm.isDownloadExternallyManaged).toBe(true);
    });

    it('marks the upload as optional when external download management is on', async () => {
        const store = Shopware.Store.get('swProductDetail');
        store.product.type = 'digital';
        store.isDownloadExternallyManaged = true;

        const wrapper = await createWrapper();
        await flushPromises();

        expect(wrapper.getComponent({ name: 'sw-product-download-form' }).props('required')).toBe(false);

        wrapper.vm.onDownloadExternalManagementChange(false);
        await flushPromises();

        expect(wrapper.getComponent({ name: 'sw-product-download-form' }).props('required')).toBe(true);
    });

    it('should render media card title as mt-card title', async () => {
        const wrapper = await createWrapper();

        await flushPromises();

        const cardElement = wrapper.get('.sw-product-detail-base__media');
        const cardTitleWrapper = cardElement.get('.sw-inherit-wrapper__card-title');
        const cardTitle = cardTitleWrapper.get('h3.mt-card__title');

        expect(cardTitleWrapper.classes()).toContain('sw-inherit-wrapper__card-title');
        expect(cardTitle.classes()).toEqual(['mt-card__title']);
        expect(cardTitle.text()).toBe('sw-product.detailBase.cardTitleMedia');
    });

    /** @characterization */
    it('should show correct deliverability card for a digital product', async () => {
        const wrapper = await createWrapper();

        Shopware.Store.get('swProductDetail').product = {
            ...Shopware.Store.get('swProductDetail').product,
            type: 'digital',
        };

        await flushPromises();

        expect(wrapper.find('.sw-product-detail-base__deliverability').exists()).toBe(false);
        expect(wrapper.find('.sw-product-detail-base__deliverability-downloadable').exists()).toBe(true);
    });

    it('should get media default folder id when component got created', async () => {
        const wrapper = await createWrapper();

        wrapper.vm.getMediaDefaultFolderId = jest.fn(() => {
            return Promise.resolve('SOME-ID');
        });

        wrapper.vm.createdComponent();

        expect(wrapper.vm.getMediaDefaultFolderId).toHaveBeenCalledTimes(1);
        wrapper.vm.getMediaDefaultFolderId.mockRestore();
    });

    it('should able to open media modal', async () => {
        const wrapper = await createWrapper();

        const productMediaFrom = wrapper.findComponent('sw-product-media-form-stub');
        await productMediaFrom.vm.$emit('media-open');

        const mediaModal = wrapper.findComponent('sw-media-modal-v2-stub');

        expect(mediaModal.exists()).toBe(true);
        expect(mediaModal.attributes('entity-context')).toBe('product');
    });

    /**
     * The product media modal rejected 3D model uploads.
     * @regression
     * @see https://github.com/shopware/shopware/issues/19305
     */
    it('should accept images, videos and 3d models in the media modal', async () => {
        const wrapper = await createWrapper();

        const productMediaFrom = wrapper.findComponent('sw-product-media-form-stub');
        await productMediaFrom.vm.$emit('media-open');

        const mediaModal = wrapper.findComponent('sw-media-modal-v2-stub');

        expect(mediaModal.attributes('file-accept')).toBe('image/*,video/*,model/gltf-binary');
    });

    it('should able to close media modal', async () => {
        const wrapper = await createWrapper();

        const productMediaFrom = wrapper.findComponent('sw-product-media-form-stub');
        await productMediaFrom.vm.$emit('media-open');

        const mediaModal = wrapper.findComponent('sw-media-modal-v2-stub');
        await mediaModal.vm.$emit('modal-close');

        expect(mediaModal.exists()).toBe(false);
    });

    it('should not be able to add a null media', async () => {
        const wrapper = await createWrapper();

        const spyOnAddMedia = jest.spyOn(wrapper.vm, 'addMedia');

        const productMediaFrom = wrapper.findComponent('sw-product-media-form-stub');
        await productMediaFrom.vm.$emit('media-open');

        const mediaModal = wrapper.findComponent('sw-media-modal-v2-stub');
        await mediaModal.vm.$emit('media-modal-selection-change', null);

        expect(spyOnAddMedia).not.toHaveBeenCalled();
    });

    it('should be able to add a new media', async () => {
        const wrapper = await createWrapper();

        const media = {
            id: 'id',
            fileName: 'fileName',
            fileSize: 101,
            url: 'http://image.jpg',
        };

        const productMediaFrom = wrapper.findComponent('sw-product-media-form-stub');
        await productMediaFrom.vm.$emit('media-open');

        const mediaModal = wrapper.findComponent('sw-media-modal-v2-stub');
        await mediaModal.vm.$emit('media-modal-selection-change', [media]);

        expect(wrapper.vm.product.media).toEqual(
            expect.arrayContaining([
                {
                    id: 'id',
                    media: {
                        id: 'id',
                        url: 'http://image.jpg',
                    },
                    mediaId: 'id',
                    position: 0,
                },
            ]),
        );
    });

    it('should not be able to add a new media', async () => {
        const wrapper = await createWrapper();

        wrapper.vm.createNotificationError = jest.fn();

        const media = {
            id: 'id',
            fileName: 'fileName',
            fileSize: 101,
            url: 'http://image.jpg',
        };

        Shopware.Store.get('swProductDetail').product = {
            ...Shopware.Store.get('swProductDetail').product,
            media: new EntityCollection('', '', {}, {}, [
                {
                    id: 'id',
                    media: {
                        id: 'id',
                        url: 'http://image.jpg',
                    },
                    mediaId: 'id',
                    position: 0,
                },
            ]),
        };

        const productMediaFrom = wrapper.findComponent('sw-product-media-form-stub');
        await productMediaFrom.vm.$emit('media-open');

        const mediaModal = wrapper.findComponent('sw-media-modal-v2-stub');
        await mediaModal.vm.$emit('media-modal-selection-change', [media]);

        expect(wrapper.vm.createNotificationError).toHaveBeenCalledWith({
            message: 'sw-product.mediaForm.errorMediaItemDuplicated',
        });

        wrapper.vm.createNotificationError.mockRestore();
    });

    it('should set media as cover when product media is empty and media is not glb file', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const media = { id: 'id', fileName: 'fileName', fileSize: 101 };

        const productMediaFrom = wrapper.findComponent('sw-product-media-form-stub');
        await productMediaFrom.vm.$emit('media-open');

        const mediaModal = wrapper.findComponent('sw-media-modal-v2-stub');
        await mediaModal.vm.$emit('media-modal-selection-change', [media]);

        expect(wrapper.vm.product.coverId).toBe(media.id);
    });

    it('should show Promotion Switch of General card', async () => {
        const wrapper = await createWrapper();

        const promotionSwitch = wrapper.find('.sw-product-basic-form__promotion-switch');
        expect(promotionSwitch.attributes().style).toBeFalsy();
    });

    it('should show Labelling card', async () => {
        const wrapper = await createWrapper();

        const labellingCardElement = wrapper.find('.sw-product-detail-base__labelling-card');
        expect(labellingCardElement.attributes().style).toBeFalsy();
    });

    it('should show Media card', async () => {
        const wrapper = await createWrapper();

        const mediaCardElement = wrapper.find('.sw-product-detail-base__media');
        expect(mediaCardElement.attributes().style).toBeFalsy();
    });

    /**
     * The advanced mode switch is gone, so stored advanced mode settings must not hide anything.
     * @regression
     * @see https://github.com/shopware/shopware/issues/14272
     * @deprecated tag:v6.8.0 - Test will be removed together with the `advancedModeSetting` and `modeSettings` store state.
     */
    it.deprecated('v6.8.0.0')('shows all cards although the stored advanced mode settings hide them', async () => {
        const wrapper = await createWrapper();

        const store = Shopware.Store.get('swProductDetail');
        store.advancedModeSetting = { value: { advancedMode: { enabled: false } } };
        store.modeSettings = [];
        await flushPromises();

        [
            '.sw-product-basic-form__promotion-switch',
            '.sw-product-detail-base__info',
            '.sw-product-detail-base__prices',
            '.sw-product-detail-base__deliverability',
            '.sw-product-detail-base__visibility-structure',
            '.sw-product-detail-base__media',
            '.sw-product-detail-base__labelling-card',
        ].forEach((selector) => {
            expect(wrapper.get(selector).attributes().style).toBeFalsy();
        });
    });

    /**
     * @characterization
     * @deprecated tag:v6.8.0 - Test will be removed together with `showModeSetting`.
     */
    it.deprecated('v6.8.0.0')('reports `showModeSetting` as deprecated', async () => {
        const wrapper = await createWrapper();

        // eslint-disable-next-line sw-test-rules/no-vm-access -- reading the deprecated computed directly is what reports it
        expect(wrapper.vm.showModeSetting).toBe(true);

        expect(deprecations).toHaveTriggered(
            'sw-product-detail-base.showModeSetting is deprecated. Will be removed without replacement.',
        );
    });

    /**
     * @characterization
     * @deprecated tag:v6.9.0 - Test will be removed together with `showProductCard()`.
     */
    it.deprecated('v6.9.0.0')('reports `showProductCard()` as deprecated', async () => {
        const wrapper = await createWrapper();

        // eslint-disable-next-line sw-test-rules/no-vm-access -- calling the deprecated method directly is what reports it
        expect(wrapper.vm.showProductCard('media')).toBe(true);

        expect(deprecations).toHaveTriggered(
            'sw-product-detail-base.showProductCard() is deprecated. Will be removed without replacement.',
        );
    });

    /**
     * @characterization
     * @deprecated tag:v6.9.0 - Test will be removed together with the `showProductCard()` store action.
     */
    it.deprecated('v6.9.0.0')('reports the `showProductCard()` store action as deprecated', () => {
        expect(Shopware.Store.get('swProductDetail').showProductCard('media')).toBe(true);

        expect(deprecations).toHaveTriggered(
            'swProductDetail.showProductCard() is deprecated. Will be removed without replacement.',
        );
    });

    /**
     * @characterization
     * @deprecated tag:v6.8.0 - Test will be removed together with the `showModeSetting` and `advanceModeEnabled` store getters.
     */
    it.deprecated('v6.8.0.0')('reports the `showModeSetting` and `advanceModeEnabled` store getters as deprecated', () => {
        expect(Shopware.Store.get('swProductDetail').showModeSetting).toBe(true);
        expect(Shopware.Store.get('swProductDetail').advanceModeEnabled).toBe(true);

        expect(deprecations).toHaveTriggered(
            'swProductDetail.showModeSetting is deprecated. Will be removed without replacement.',
        );
        expect(deprecations).toHaveTriggered(
            'swProductDetail.advanceModeEnabled is deprecated. Will be removed without replacement.',
        );
    });

    describe('core use of the deprecated advanced mode members', () => {
        afterEach(() => {
            Shopware.Component.getOverrideRegistry().delete('sw-product-detail-base');
        });

        /**
         * @characterization
         * @deprecated tag:v6.8.0 - Test will be removed together with `showModeSetting`.
         */
        it.deprecated('v6.8.0.0')('hides the fields that an override of `showModeSetting` hides', async () => {
            Shopware.Feature.silence('V6_8_0_0', () => {
                Shopware.Component.override('sw-product-detail-base', {
                    computed: {
                        showModeSetting() {
                            return false;
                        },
                    },
                });
            });

            const wrapper = await createWrapper();
            await flushPromises();

            expect(wrapper.get('.sw-product-basic-form__promotion-switch').attributes().style).toBe('display: none;');
        });

        /**
         * @characterization
         * @deprecated tag:v6.9.0 - Test will be removed together with `showProductCard()`.
         */
        it.deprecated('v6.9.0.0')('hides the cards that an override of `showProductCard()` hides', async () => {
            Shopware.Feature.silence('V6_9_0_0', () => {
                Shopware.Component.override('sw-product-detail-base', {
                    methods: {
                        showProductCard(key) {
                            return key !== 'prices';
                        },
                    },
                });
            });

            const wrapper = await createWrapper();
            await flushPromises();

            expect(wrapper.get('.sw-product-detail-base__prices').attributes().style).toBe('display: none;');
            expect(wrapper.get('.sw-product-detail-base__media').attributes().style).toBeFalsy();
        });
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/issues/14272
     */
    it.activeFeatureFlags(['v6.9.0.0'])('shows every card of the product', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        [
            '.sw-product-detail-base__info',
            '.sw-product-detail-base__prices',
            '.sw-product-detail-base__deliverability',
            '.sw-product-detail-base__visibility-structure',
            '.sw-product-detail-base__media',
            '.sw-product-detail-base__labelling-card',
        ].forEach((selector) => {
            expect(wrapper.get(selector).attributes().style).toBeFalsy();
        });
    });

    it('should not set media cover when adding new glb file', async () => {
        const wrapper = await createWrapper();

        const productMediaFrom = wrapper.findComponent('sw-product-media-form-stub');
        await productMediaFrom.vm.$emit('media-open');

        const media = {
            id: '3dFileId',
            fileName: '3DFile',
            fileSize: 101,
            url: 'htt://example.com/3dfile.glb',
        };

        const mediaModal = wrapper.findComponent('sw-media-modal-v2-stub');
        await mediaModal.vm.$emit('media-modal-selection-change', [media]);

        expect(wrapper.vm.product.coverId).toBeNull();
    });

    it('should able to toggle off media inheritance', async () => {
        const wrapper = await createWrapper();
        const media = {
            id: 'id',
            media: {
                id: 'id',
                url: 'http://image.jpg',
            },
            mediaId: 'id',
            position: 0,
        };

        Shopware.Store.get('swProductDetail').parentProduct = {
            ...Shopware.Store.get('swProductDetail').parentProduct,
            media: new EntityCollection('', '', {}, {}, [media]),
        };

        await nextTick();

        expect(wrapper.vm.product.media).toHaveLength(0);

        const inheritanceSwitch = wrapper.find('.sw-inheritance-switch--is-inherited .mt-icon');
        expect(inheritanceSwitch.exists()).toBe(true);

        await inheritanceSwitch.trigger('click');

        expect(wrapper.vm.product.media.first()).toEqual({
            id: media.id,
            position: media.position,
            mediaId: media.mediaId,
            productId: 'productId',
        });
    });

    it('should able to toggle on media inheritance', async () => {
        const wrapper = await createWrapper();

        const media = {
            id: 'id',
            media: {
                id: 'id',
                url: 'http://image.jpg',
            },
            mediaId: 'id',
            position: 0,
        };

        Shopware.Store.get('swProductDetail').parentProduct = {
            ...Shopware.Store.get('swProductDetail').parentProduct,
            media: new EntityCollection('', '', {}, {}, [media]),
        };

        const media1 = {
            ...media,
            id: 'id1',
            media: {
                id: 'id1',
                url: 'http://image1.jpg',
            },
            mediaId: 'id1',
        };

        Shopware.Store.get('swProductDetail').product = {
            ...Shopware.Store.get('swProductDetail').product,
            media: new EntityCollection('', '', {}, {}, [media1]),
        };

        await nextTick();

        expect(wrapper.vm.product.media.first()).toEqual(media1);

        const notInheritanceSwitch = wrapper.find('.sw-inheritance-switch--is-not-inherited .mt-icon');
        expect(notInheritanceSwitch.exists()).toBe(true);

        await notInheritanceSwitch.trigger('click');

        expect(wrapper.vm.product.media).toHaveLength(0);
    });
});
