/* eslint-disable sw-test-rules/test-file-max-lines-warning */

/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import { reactive } from 'vue';

import EntityCollection from 'src/core/data/entity-collection.data';
import Criteria from 'src/core/data/criteria.data';
import 'src/module/sw-cms/mixin/sw-cms-state.mixin';
import CmsPageTypeService from '../../../sw-cms/service/cms-page-type.service';

const { CMS } = Shopware.Constants;

const categoryID = 'TEST-CATEGORY-ID';
const productID = 'TEST-PRODUCT-ID';
const mediaID = 'TEST-MEDIA-ID';

// Without afterEach by default, like the router mocks of plugin tests
async function createWrapper(versionId = '0fa91ce3e96a4bc2be4bd9ce752c3425', $router = { push: jest.fn() }) {
    const cmsPageTypeService = new CmsPageTypeService();
    const repositoryFactoryCmsBlockMock = {
        clone: jest.fn(() =>
            Promise.resolve({
                id: 'cloned-block-id',
            }),
        ),
        get: jest.fn(() =>
            Promise.resolve({
                id: 'cloned-block-id',
                position: 1,
                slots: [],
                visibility: [
                    {
                        mobile: true,
                        tablet: true,
                        desktop: true,
                    },
                ],
            }),
        ),
        save: jest.fn(() => Promise.resolve()),
    };
    const repositoryFactoryCmsSectionMock = {
        clone: jest.fn(() =>
            Promise.resolve({
                id: 'cloned-section-id',
            }),
        ),
        get: jest.fn(() =>
            Promise.resolve({
                id: 'cloned-section-id',
                position: 1,
                blocks: [],
                visibility: [
                    {
                        mobile: true,
                        tablet: true,
                        desktop: true,
                    },
                ],
            }),
        ),
        save: jest.fn(() => Promise.resolve()),
    };
    const repositoryFactoryDefaultMock = {
        search: () =>
            Promise.resolve(
                new EntityCollection(
                    '',
                    '',
                    Shopware.Context.api,
                    null,
                    [
                        {
                            name: 'defaultRepository',
                        },
                    ],
                    1,
                ),
            ),
        get: () =>
            Promise.resolve({
                sections: [
                    {
                        blocks: [],
                        visibility: [
                            {
                                mobile: true,
                                tablet: true,
                                desktop: true,
                            },
                        ],
                    },
                ],
                type: CMS.PAGE_TYPES.LANDING,
                versionId: versionId,
            }),
        save: jest.fn(() => Promise.resolve()),
        clone: jest.fn(() => Promise.resolve()),
    };

    return mount(
        await wrapTestComponent('sw-cms-detail', {
            sync: true,
        }),
        {
            global: {
                renderStubDefaultSlot: true,
                stubs: {
                    'sw-page': {
                        template: `
                        <div class="sw-page">
                            <slot name="smart-bar-actions"></slot>
                            <slot name="content"></slot>
                            <slot></slot>
                        </div>
                    `,
                    },
                    'sw-cms-toolbar': await wrapTestComponent('sw-cms-toolbar'),

                    'sw-language-switch': true,
                    'sw-router-link': true,
                    'router-link': true,
                    'sw-button-process': true,
                    'sw-cms-stage-add-section': true,
                    'sw-cms-sidebar': await wrapTestComponent('sw-cms-sidebar'),
                    'sw-sidebar-item': {
                        template: `
                        <div class="sw-sidebar-item">
                            <slot></slot>
                        </div>
                    `,
                        props: ['disabled'],
                        methods: {
                            openContent() {
                                this.$emit('openContent');
                            },
                        },
                    },
                    'sw-sidebar-collapse': await wrapTestComponent('sw-sidebar-collapse'),
                    'sw-cms-detail': await wrapTestComponent('sw-cms-detail'),
                    'sw-cms-block': await wrapTestComponent('sw-cms-block'),
                    'sw-cms-block-config': await wrapTestComponent('sw-cms-block-config'),
                    'sw-cms-section-config': await wrapTestComponent('sw-cms-section-config'),
                    'sw-cms-section-actions': await wrapTestComponent('sw-cms-section-actions'),
                    'mt-loader': true,
                    'sw-cms-section': await wrapTestComponent('sw-cms-section'),
                    'sw-cms-layout-assignment-modal': true,
                    'sw-app-actions': true,
                    'sw-overlay': true,
                    'sw-cms-page-form': true,
                    'sw-cms-missing-element-modal': true,
                    'sw-product-variant-info': true,
                    'sw-select-result': true,
                    'sw-entity-single-select': true,
                    'sw-empty-state': true,
                    'sw-cms-block-layout-config': true,
                    'sw-cms-visibility-config': true,
                    'sw-context-menu-item': true,
                    'sw-context-button': true,
                    'sw-cms-sidebar-nav-element': true,
                    'sw-sidebar': true,
                    'sw-checkbox-field': true,
                    'sw-cms-visibility-toggle': true,
                    'sw-cms-stage-add-block': true,
                    'sw-cms-slot': true,
                    'sw-colorpicker': true,
                    'sw-media-compact-upload-v2': true,
                    'sw-upload-listener': true,
                    'sw-modal': {
                        template: `
                    <div class="sw-modal-stub">
                        <slot></slot>

                        <div class="modal-footer">
                            <slot name="modal-footer"></slot>
                        </div>
                    </div>
                `,
                    },
                    'sw-confirm-modal': {
                        template: '<div></div>',
                        props: ['text'],
                    },
                },
                mocks: {
                    $route: reactive({ params: { id: '1a' } }),
                    $router,
                    $device: {
                        getSystemKey: () => 'Strg',
                    },
                },

                provide: {
                    mediaDefaultFolderService: {
                        getDefaultFolderId: () => Promise.resolve('default-folder-id'),
                    },
                    cmsPageTypeService,
                    cmsBlockFavorites: {
                        isFavorite() {
                            return false;
                        },
                    },
                    entityFactory: {},
                    entityHydrator: {},
                    loginService: {},
                    cmsService: {
                        getCmsBlockRegistry: () => {
                            return {
                                'product-listing': {},
                            };
                        },
                        isBlockAllowedInPageType: () => {
                            return true;
                        },
                        getCmsBlockConfigByName(name) {
                            return this.getCmsBlockRegistry()[name] ?? null;
                        },
                    },
                    appCmsService: {},
                    cmsDataResolverService: {
                        resolve: () => Promise.reject('foo'),
                    },
                    systemConfigApiService: {
                        getValues: () => {
                            return {
                                'core.cms.default_category_cms_page': '1a',
                                'core.cms.default_product_cms_page': '1a',
                            };
                        },
                    },
                    repositoryFactory: {
                        create: (name) => {
                            switch (name) {
                                case 'cms_block':
                                    return repositoryFactoryCmsBlockMock;
                                case 'cms_section':
                                    return repositoryFactoryCmsSectionMock;
                                case 'category':
                                    return {
                                        search: () =>
                                            Promise.resolve([
                                                {
                                                    id: categoryID,
                                                    products: {
                                                        entity: 'product',
                                                        source: 'source',
                                                    },
                                                    mediaId: mediaID,
                                                    media: {
                                                        id: mediaID,
                                                    },
                                                },
                                            ]),
                                    };
                                case 'product':
                                    return {
                                        search: () => Promise.resolve([{ id: productID }]),
                                    };
                                default:
                                    return repositoryFactoryDefaultMock;
                            }
                        },
                    },
                },
            },
        },
    );
}

const shopwareStoreGetter = Shopware.Store.get;

describe('module/sw-cms/page/sw-cms-detail', () => {
    beforeEach(async () => {
        Shopware.Store.get = shopwareStoreGetter;
        Shopware.Store.get('cmsPage').$reset();

        jest.spyOn(global.console, 'warn').mockImplementation(() => {});
        jest.resetModules();
        jest.clearAllMocks();

        global.activeAclRoles = [];
    });

    afterEach(() => {
        Shopware.Store.get('shopwareApps').selectedIds = [];
    });

    it('should select the displayed layout for app action buttons', async () => {
        // Leaving waits for the outcome of the navigation.
        const wrapper = await createWrapper(undefined, { push: jest.fn(), afterEach: jest.fn() });
        await flushPromises();

        expect(Shopware.Store.get('shopwareApps').selectedIds).toEqual(['1a']);

        wrapper.vm.$options.beforeRouteLeave.call(wrapper.vm);

        expect(Shopware.Store.get('shopwareApps').selectedIds).toEqual([]);
    });

    it('should select the new layout for app action buttons when navigating to another layout', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        wrapper.vm.$route.params.id = '2b';
        await flushPromises();

        expect(wrapper.vm.pageId).toBe('2b');
        expect(Shopware.Store.get('shopwareApps').selectedIds).toEqual(['2b']);
    });

    it('should disable all fields when ACL rights are missing', async () => {
        const wrapper = await createWrapper();
        await flushPromises();
        await wrapper.setData({
            isLoading: false,
        });

        const formIcon = wrapper.find('.mt-icon.icon--regular-bars-square');
        expect(formIcon.classes()).toContain('is--disabled');

        const saveAction = wrapper.find('.sw-cms-detail__save-action');
        expect(saveAction.attributes().disabled).toBe('true');

        const cmsStageAddSections = wrapper.findAll('sw-cms-stage-add-section-stub');
        expect(cmsStageAddSections).toHaveLength(2);
        cmsStageAddSections.forEach((cmsStageAddSection) => {
            expect(cmsStageAddSection.attributes().disabled).toBe('true');
        });

        const cmsSectionActions = wrapper.find('.sw-cms-section__actions');
        expect(cmsSectionActions.classes()).toContain('is--disabled');

        const cmsSidebarItems = wrapper.findAll('.sw-cms-sidebar .sw-sidebar-item');
        expect(cmsSidebarItems).toHaveLength(5);
    });

    it('should enable all fields when ACL rights are missing', async () => {
        global.activeAclRoles = ['cms.editor'];

        const wrapper = await createWrapper();
        await flushPromises();
        await wrapper.setData({
            isLoading: false,
        });

        const formIcon = wrapper.find('.mt-icon.icon--regular-bars-square');
        expect(formIcon.classes()).not.toContain('is--disabled');

        const saveAction = wrapper.find('.sw-cms-detail__save-action');
        expect(saveAction.attributes().disabled).toBeUndefined();

        const cmsStageAddSections = wrapper.findAll('sw-cms-stage-add-section-stub');
        expect(cmsStageAddSections).toHaveLength(2);
        cmsStageAddSections.forEach((cmsStageAddSection) => {
            expect(cmsStageAddSection.attributes().disabled).toBeUndefined();
        });

        const stageSection = wrapper.find('.sw-cms-stage-section');
        expect(stageSection.attributes().disabled).toBeUndefined();

        const cmsSidebar = wrapper.find('.sw-cms-sidebar');
        expect(cmsSidebar.attributes().disabled).toBeUndefined();
    });

    /**
     * Locked or loading CMS pages could still be saved via keyboard actions.
     * @regression
     * @see https://github.com/shopware/shopware/issues/18793
     */
    it.each([
        ['missing ACL rights', [], false],
        ['a locked page', ['cms.editor'], false],
        ['a loading page', ['cms.editor'], false],
    ])('should not save when %s', async (reason, aclRoles, expectedCanSave) => {
        global.activeAclRoles = aclRoles;

        const wrapper = await createWrapper();
        await flushPromises();
        await wrapper.setData({
            isLoading: reason === 'a loading page',
            page: {
                locked: reason === 'a locked page',
            },
        });

        const saveSpy = jest.spyOn(wrapper.vm.pageRepository, 'save');

        expect(wrapper.vm.canSave).toBe(expectedCanSave);
        expect(wrapper.find('.sw-cms-detail__save-action').attributes().disabled).toBe('true');
        expect(wrapper.vm.$options.shortcuts['SYSTEMKEY+S'].active.call(wrapper.vm)).toBe(false);

        await wrapper.vm.onSave();
        await wrapper.vm.onSaveEntity();

        expect(saveSpy).not.toHaveBeenCalled();
    });

    it('should have warning message if there are more than 1 product page element in product page layout', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        wrapper.vm.createNotificationError = jest.fn();

        await wrapper.setData({
            page: {
                type: CMS.PAGE_TYPES.PRODUCT_DETAIL,
                name: 'Product page',
                sections: [
                    {
                        blocks: [
                            {
                                slots: [{ type: 'buy-box' }, { type: 'buy-box' }],
                            },
                        ],
                        visibility: [{ mobile: true, tablet: true, desktop: true }],
                    },
                ],
            },
        });

        const { uniqueSlotCount } = wrapper.vm.getSlotValidations(wrapper.vm.page.sections);
        const buyBoxElements = uniqueSlotCount.buyBox;
        expect(buyBoxElements.count).toBe(2);

        expect(wrapper.vm.slotValidation()).toBe(false);
        expect(wrapper.vm.validationWarnings).toHaveLength(2);
    });

    /**
     * Saving an incomplete product page layout opened the missing-elements modal
     * without naming the missing slots.
     * @regression
     * @see https://github.com/shopware/shopware/issues/23981
     */
    it('should name the missing product page elements in the modal', async () => {
        localStorage.removeItem('cmsMissingElementDontRemind');
        global.activeAclRoles = ['cms.editor'];
        const wrapper = await createWrapper();
        await flushPromises();

        const page = (slots) => ({
            type: CMS.PAGE_TYPES.PRODUCT_DETAIL,
            name: 'Product page',
            sections: [{ blocks: [{ slots }], visibility: [{ mobile: true, tablet: true, desktop: true }] }],
        });
        const save = async (slots) => {
            await wrapper.setData({ isLoading: false, page: page(slots) });
            await wrapper.find('.sw-cms-detail__save-action').trigger('click');
        };
        const missing = () => {
            return wrapper.findComponent('sw-cms-missing-element-modal-stub').attributes('missing-elements') ?? '';
        };

        await save([{ type: 'buy-box' }]);
        expect(missing()).toBe('productDescriptionReviews,crossSelling');

        await save([{ type: 'buy-box' }]);
        expect(missing()).toBe('productDescriptionReviews,crossSelling');

        await save([
            { type: 'buy-box' },
            { type: 'product-description-reviews' },
            { type: 'cross-selling' },
        ]);
        expect(missing()).toBe('');
    });

    it('should not show layout assignment when saving', async () => {
        global.activeAclRoles = ['cms.editor'];

        const wrapper = await createWrapper();
        await flushPromises();
        const openLayoutAssignmentModalSpy = jest.spyOn(wrapper.vm, 'openLayoutAssignmentModal');
        const SaveSpy = jest.spyOn(wrapper.vm.pageRepository, 'save');

        await flushPromises();

        await wrapper.setData({
            isLoading: false,
            page: {
                name: 'My custom layout',
                type: CMS.PAGE_TYPES.LISTING,
                categories: new EntityCollection(null, null, null, new Criteria(1, 25)),
                sections: [
                    {
                        name: 'Section 1',
                        blocks: [
                            {
                                name: 'Test block',
                                type: 'product-listing',
                                slots: [],
                            },
                        ],
                        visibility: [{ mobile: true, tablet: true, desktop: true }],
                    },
                ],
            },
        });

        // Save the current layout
        await wrapper.vm.onSave();

        // Layout assignment should not be shown and save operation should be executed
        expect(openLayoutAssignmentModalSpy).toHaveBeenCalledTimes(0);
        expect(SaveSpy).toHaveBeenCalledTimes(1);
        expect(wrapper.vm.showLayoutAssignmentModal).toBe(false);
        expect(wrapper.find('sw-cms-layout-assignment-modal-stub').exists()).toBe(false);
    });

    it('should get preview entity for categories', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        wrapper.vm.createNotificationError = () => {};

        await wrapper.setData({
            page: {
                type: CMS.PAGE_TYPES.LISTING,
            },
        });

        const State = Shopware.Store._rootState.state.value.cmsPage;

        await flushPromises();

        wrapper.vm.onDemoEntityChange();

        await flushPromises();

        expect(State.currentDemoEntity).toMatchObject({
            id: categoryID,
            media: {
                id: mediaID,
            },
        });
        expect(State.currentDemoProducts).toMatchObject([{ id: productID }]);

        wrapper.vm.onDemoEntityChange('TEST-ID');

        await flushPromises();

        expect(State.currentDemoEntity).toMatchObject({
            id: categoryID,
            media: {
                id: mediaID,
            },
        });
        expect(State.currentDemoProducts).toMatchObject([{ id: productID }]);
    });

    it('should get preview entity for products', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        wrapper.vm.createNotificationError = () => {};

        await wrapper.setData({
            page: {
                type: CMS.PAGE_TYPES.PRODUCT_DETAIL,
            },
        });

        const State = Shopware.Store._rootState.state.value.cmsPage;

        await flushPromises();

        wrapper.vm.onDemoEntityChange();

        await flushPromises();

        expect(State.currentDemoEntity).toBeNull();
        expect(State.currentDemoProducts).toEqual([]);

        wrapper.vm.onDemoEntityChange('TEST-ID');

        await flushPromises();

        expect(State.currentDemoEntity).toMatchObject({ id: productID });
        expect(State.currentDemoProducts).toEqual([]);
    });

    it('should allow setting the default layout', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const idStub = 'some-id';
        await wrapper.setData({
            page: { id: idStub },
        });

        wrapper.vm.createNotificationError = () => {};

        const saveSpy = jest.fn();
        wrapper.vm.systemConfigApiService.saveValues = saveSpy;

        expect(wrapper.vm.showLayoutAssignmentModal).toBe(false);
        wrapper.findComponent('.sw-cms-sidebar').vm.$emit('open-layout-set-as-default');
        await flushPromises();

        expect(wrapper.vm.showLayoutSetAsDefaultModal).toBe(true);

        wrapper.findComponent('.sw-cms-detail__confirm-set-as-default-modal').vm.$emit('confirm');
        await flushPromises();

        expect(wrapper.vm.showLayoutSetAsDefaultModal).toBe(false);

        expect(saveSpy).toHaveBeenCalledTimes(1);
    });

    it('should not assign as default layout if is not on live version', async () => {
        global.activeAclRoles = ['system_config:read'];
        const wrapper = await createWrapper('not-live-version-id');

        expect(wrapper.vm.isDefaultLayout).toBe(false);
    });

    it('should assign as default layout if is on live version', async () => {
        global.activeAclRoles = ['system_config:read'];
        const wrapper = await createWrapper();

        await wrapper.setData({
            page: {
                id: '1a',
                versionId: '0fa91ce3e96a4bc2be4bd9ce752c3425',
            },
        });

        expect(wrapper.vm.isDefaultLayout).toBe(true);
    });

    it('should not set the default layout when canceling and closing', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        wrapper.vm.createNotificationError = () => {};

        const saveSpy = jest.fn();
        wrapper.vm.systemConfigApiService.saveValues = saveSpy;

        expect(wrapper.vm.showLayoutAssignmentModal).toBe(false);
        wrapper.findComponent('.sw-cms-sidebar').vm.$emit('open-layout-set-as-default');
        await flushPromises();

        expect(wrapper.vm.showLayoutSetAsDefaultModal).toBe(true);

        const confirmModal = wrapper.findComponent('.sw-cms-detail__confirm-set-as-default-modal');

        expect(confirmModal.props('text')).toBe('sw-cms.components.setDefaultLayoutModal.infoText');

        confirmModal.vm.$emit('close');
        await flushPromises();

        expect(wrapper.vm.showLayoutSetAsDefaultModal).toBe(false);

        wrapper.findComponent('.sw-cms-sidebar').vm.$emit('open-layout-set-as-default');
        await flushPromises();

        expect(wrapper.vm.showLayoutSetAsDefaultModal).toBe(true);

        wrapper.findComponent('.sw-cms-detail__confirm-set-as-default-modal').vm.$emit('cancel');
        await flushPromises();

        expect(wrapper.vm.showLayoutSetAsDefaultModal).toBe(false);
        expect(saveSpy).toHaveBeenCalledTimes(0);
    });

    it('should limit association loading in the loadPageCriteria', async () => {
        const wrapper = await createWrapper();
        const criteria = wrapper.vm.loadPageCriteria;

        [
            'categories',
            'landingPages',
            'products',
            'products.manufacturer',
        ].forEach((association) => {
            expect(criteria.getAssociation(association).getLimit()).toBe(25);
        });
    });

    it('should set the currentPageType in the cmsPage', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        let State = Shopware.Store._rootState.state.value.cmsPage;
        expect(State.currentPageType).toBe(CMS.PAGE_TYPES.LANDING);

        wrapper.findComponent('.sw-cms-sidebar').vm.$emit('page-type-change', CMS.PAGE_TYPES.SHOP);
        await flushPromises();

        State = Shopware.Store._rootState.state.value.cmsPage;
        expect(State.currentPageType).toBe(CMS.PAGE_TYPES.SHOP);
        expect(wrapper.vm.page.type).toBe(CMS.PAGE_TYPES.SHOP);
    });

    it('should emulate the browser back button if there is browser history', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const backSpy = jest.fn();
        const pushSpy = jest.fn();

        wrapper.vm.$router.back = backSpy;
        wrapper.vm.$router.push = pushSpy;

        await wrapper.get('.sw-cms-detail__back-btn').trigger('click');

        expect(backSpy).toHaveBeenCalledTimes(0);
        expect(pushSpy).toHaveBeenCalledWith({ name: 'sw.cms.index' });
    });

    it('should go to the cms listing page if the browser history is empty', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        window.history.pushState({ name: 'Product Listing' }, null, null);
        window.history.pushState({ name: 'Product Detail' }, null, null);
        window.history.pushState({ name: 'CMS Detail' }, null, null);

        const backSpy = jest.fn();
        const pushSpy = jest.fn();

        wrapper.vm.$router.back = backSpy;
        wrapper.vm.$router.push = pushSpy;

        await wrapper.get('.sw-cms-detail__back-btn').trigger('click');

        expect(backSpy).toHaveBeenCalledTimes(1);
        expect(pushSpy).toHaveBeenCalledTimes(0);
    });

    it('should duplicate a block correctly', async () => {
        global.activeAclRoles = ['cms.editor'];
        const wrapper = await createWrapper();

        await flushPromises();

        await wrapper.setData({
            page: {
                name: 'Test layout',
                type: CMS.PAGE_TYPES.LISTING,
                sections: new EntityCollection(null, 'cms_section', wrapper.vm.layoutVersionContext, new Criteria(1, 25), [
                    {
                        name: 'Section 1',
                        visibility: {
                            mobile: true,
                            tablet: true,
                            desktop: true,
                        },
                        blocks: new EntityCollection(
                            null,
                            'cms_block',
                            wrapper.vm.layoutVersionContext,
                            new Criteria(1, 25),
                            [
                                {
                                    id: 'main-block-id',
                                    type: 'product-listing',
                                    position: 0,
                                    slots: [],
                                    visibility: {
                                        mobile: true,
                                        tablet: true,
                                        desktop: true,
                                    },
                                },
                            ],
                        ),
                    },
                ]),
            },
        });

        await flushPromises();

        const blockConfig = wrapper.find('.sw-cms-block__config-overlay');
        await blockConfig.trigger('click');
        expect(blockConfig.classes()).toContain('is--active');

        await flushPromises();

        const duplicateButton = wrapper.find('.sw-cms-block-config__quickaction');
        await duplicateButton.trigger('click');

        expect(wrapper.vm.blockRepository.clone).toHaveBeenCalledWith(
            'main-block-id',
            { overwrites: { position: 1 }, cloneChildren: true },
            wrapper.vm.layoutVersionContext,
        );

        const blocks = wrapper.vm.page.sections[0].blocks;
        expect(blocks).toHaveLength(2);
        expect(blocks[1].id).toBe('cloned-block-id');
        expect(blocks[1].position).toBe(1);
    });

    it('should duplicate a section correctly', async () => {
        global.activeAclRoles = ['cms.editor'];
        const wrapper = await createWrapper();

        await flushPromises();

        await wrapper.setData({
            page: {
                name: 'Test layout',
                type: CMS.PAGE_TYPES.LISTING,
                sections: new EntityCollection(null, 'cms_section', wrapper.vm.layoutVersionContext, new Criteria(1, 25), [
                    {
                        name: 'Section 1',
                        id: 'main-section-id',
                        visibility: {
                            mobile: true,
                            tablet: true,
                            desktop: true,
                        },
                        position: 0,
                        blocks: new EntityCollection(
                            null,
                            'cms_block',
                            wrapper.vm.layoutVersionContext,
                            new Criteria(1, 25),
                            [
                                {
                                    id: 'main-block-id',
                                    type: 'product-listing',
                                    position: 0,
                                    slots: [],
                                    visibility: {
                                        mobile: true,
                                        tablet: true,
                                        desktop: true,
                                    },
                                },
                            ],
                        ),
                    },
                ]),
            },
        });

        await flushPromises();

        const sectionConfig = wrapper.find('.sw-cms-section__action');
        await sectionConfig.trigger('click');

        await flushPromises();

        const duplicateButton = wrapper.find('.sw-cms-section-config__quickaction');
        await duplicateButton.trigger('click');

        expect(wrapper.vm.sectionRepository.clone).toHaveBeenCalledWith(
            'main-section-id',
            { overwrites: { position: 1 }, cloneChildren: true },
            wrapper.vm.layoutVersionContext,
        );

        const sections = wrapper.vm.page.sections;
        expect(sections).toHaveLength(2);
        expect(sections[1].id).toBe('cloned-section-id');
        expect(sections[1].position).toBe(1);
    });

    it('should reset all related stores', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        const mockCmsPageStore = {
            $reset: jest.fn(),
        };
        const mockCategoryStore = {
            $reset: jest.fn(),
        };
        const mockProductStore = {
            $reset: jest.fn(),
        };

        Shopware.Store.get = jest.fn().mockImplementation((storeName) => {
            switch (storeName) {
                case 'cmsPage':
                    return mockCmsPageStore;
                case 'swCategoryDetail':
                    return mockCategoryStore;
                case 'swProductDetail':
                    return mockProductStore;
                default:
                    return shopwareStoreGetter(storeName);
            }
        });

        wrapper.vm.resetRelatedStores();

        expect(mockCmsPageStore.$reset).toHaveBeenCalledTimes(1);
        expect(mockCategoryStore.$reset).toHaveBeenCalledTimes(1);
        expect(mockProductStore.$reset).toHaveBeenCalledTimes(1);
    });

    it('detects removed CMS sections as unsaved changes', async () => {
        const wrapper = await createWrapper();
        const pageOriginSections = new EntityCollection(null, 'cms_section', Shopware.Context.api, null, [
            {
                id: 'section-id',
                blocks: new EntityCollection(null, 'cms_block', Shopware.Context.api, null, []),
            },
        ]);

        const page = {
            _isDirty: false,
            sections: new EntityCollection(null, 'cms_section', Shopware.Context.api, null, []),
        };

        expect(
            wrapper.vm.$options.methods.hasUnsavedChanges.call({ page, pageOrigin: { sections: pageOriginSections } }),
        ).toBeTruthy();
    });

    it('detects removed CMS blocks as unsaved changes', async () => {
        const wrapper = await createWrapper();
        const pageOriginSections = new EntityCollection(null, 'cms_section', Shopware.Context.api, null, [
            {
                id: 'section-id',
                blocks: new EntityCollection(null, 'cms_block', Shopware.Context.api, null, [{ id: 'block-id', slots: [] }]),
            },
        ]);

        const page = {
            _isDirty: false,
            sections: new EntityCollection(null, 'cms_section', Shopware.Context.api, null, [
                {
                    id: 'section-id',
                    blocks: new EntityCollection(null, 'cms_block', Shopware.Context.api, null, []),
                },
            ]),
        };

        expect(
            wrapper.vm.$options.methods.hasUnsavedChanges.call({ page, pageOrigin: { sections: pageOriginSections } }),
        ).toBeTruthy();
    });

    it('should handle stores that are not registered', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        Shopware.Store.get = jest.fn().mockImplementation((storeName) => {
            if (storeName === 'swProductDetail') {
                throw new Error('Store not registered');
            }
            return shopwareStoreGetter(storeName);
        });

        expect(() => wrapper.vm.resetRelatedStores()).not.toThrow();
    });

    it('should call resetRelatedStores in createdComponent', async () => {
        const wrapper = await createWrapper();
        const resetSpy = jest.spyOn(wrapper.vm, 'resetRelatedStores');

        await wrapper.vm.createdComponent();

        expect(resetSpy).toHaveBeenCalledTimes(1);
    });

    it('should call resetRelatedStores in beforeDestroyedComponent', async () => {
        const wrapper = await createWrapper();
        const resetSpy = jest.spyOn(wrapper.vm, 'resetRelatedStores');

        wrapper.vm.beforeDestroyedComponent();

        expect(resetSpy).toHaveBeenCalledTimes(1);
    });

    /**
     * Switching the language in the CMS designer was lost after a reload.
     * @regression
     * @see https://github.com/shopware/shopware/issues/16701
     */
    it('should set api language id on language change', async () => {
        const wrapper = await createWrapper();
        const defaultLanguageSpy = jest.spyOn(wrapper.vm.cmsPageState, 'setIsSystemDefaultLanguage');
        const setApiLanguageSpy = jest.spyOn(Shopware.Store.get('context'), 'setApiLanguageId');
        const loadPageSpy = jest.spyOn(wrapper.vm, 'loadPage');

        wrapper.vm.onChangeLanguage('new-language');

        expect(defaultLanguageSpy).toHaveBeenCalledWith(true);
        expect(setApiLanguageSpy).toHaveBeenCalledWith('new-language');
        expect(loadPageSpy).toHaveBeenCalledWith('1a');
    });
});
