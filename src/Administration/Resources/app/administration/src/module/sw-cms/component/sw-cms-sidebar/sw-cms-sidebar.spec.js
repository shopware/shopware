/* eslint-disable sw-test-rules/test-file-max-lines-warning */

/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import 'src/module/sw-cms/mixin/sw-cms-state.mixin';

const { EntityCollection, Entity } = Shopware.Data;
const { CMS } = Shopware.Constants;

function getBlockData(position, id = '1a2b') {
    return {
        id,
        position,
        sectionPosition: 0,
        slots: [
            {
                id: 'some-slot-id',
            },
        ],
    };
}

function getBlockCollection(blocks) {
    return new EntityCollection(blocks, 'blocks', null, null, blocks);
}

function getSectionCollection(sections) {
    return new EntityCollection(sections, 'sections', null, null, sections);
}

async function createWrapper(
    { cmsBlockRegistry } = { cmsBlockRegistry: null },
    pageType = CMS.PAGE_TYPES.LISTING,
    privileges = [
        'system_config:read',
        'system_config:update',
        'system_config:create',
        'system_config:delete',
    ],
) {
    localStorage.clear();

    Shopware.Store.unregister('cmsPage');

    Shopware.Store.register({
        id: 'cmsPage',
        state: () => ({
            isSystemDefaultLanguage: true,
            currentPageType: CMS.PAGE_TYPES.LISTING,
            selectedBlock: {
                id: '1a2b',
                sectionPosition: 'main',
                type: 'foo-bar',
                slots: [],
                visibility: {
                    desktop: true,
                    tablet: true,
                    mobile: true,
                },
            },
            selectedSection: {
                id: '1111',
                blocks: [],
                visibility: {
                    desktop: true,
                    tablet: true,
                    mobile: true,
                },
            },
        }),
        actions: {
            setSelectedSection(section) {
                this.selectedSection = section;
            },
            removeSelectedBlock() {
                this.selectedBlock = null;
            },
            removeSelectedSection() {
                this.selectedSection = null;
            },
            setSection(section) {
                this.removeSelectedBlock();
                this.setSelectedSection(section);
            },
        },
    });

    return mount(
        await wrapTestComponent('sw-cms-sidebar', {
            sync: true,
        }),
        {
            props: {
                page: {
                    sections: getSectionCollection([
                        new Entity('1111', 'section', {
                            type: 'sidebar',
                            blocks: getBlockCollection([
                                {
                                    id: '1a2b',
                                    sectionId: '1111',
                                    sectionPosition: 'main',
                                    type: 'foo-bar',
                                    slots: [],
                                },
                                {
                                    id: '3cd4',
                                    sectionId: '1111',
                                    sectionPosition: 'sidebar',
                                    type: 'foo-bar',
                                    slots: [],
                                },
                                {
                                    id: '5ef6',
                                    sectionId: '1111',
                                    sectionPosition: 'sidebar',
                                    type: 'foo-bar-removed',
                                    slots: [],
                                },
                                {
                                    id: '7gh8',
                                    sectionId: '1111',
                                    sectionPosition: 'main',
                                    type: 'foo-bar-removed',
                                    slots: [],
                                },
                            ]),
                        }),
                        new Entity('2222', 'section', {
                            type: 'sidebar',
                            blocks: getBlockCollection([
                                {
                                    id: 'abcd',
                                    sectionId: '2222',
                                    sectionPosition: 'main',
                                    type: 'some-type',
                                    slots: [],
                                },
                            ]),
                        }),
                    ]),
                    type: pageType,
                },
            },
            global: {
                renderStubDefaultSlot: true,
                directives: {
                    tooltip: {
                        beforeMount(el, binding) {
                            el.setAttribute('tooltip-message', binding.value.message);
                        },
                        mounted(el, binding) {
                            el.setAttribute('tooltip-message', binding.value.message);
                        },
                        updated(el, binding) {
                            el.setAttribute('tooltip-message', binding.value.message);
                        },
                    },
                },
                stubs: {
                    'sw-sidebar': true,
                    'sw-sidebar-item': {
                        template: '<div class="sw-sidebar-item"><slot /></div>',
                        props: ['disabled'],
                        methods: {
                            openContent() {
                                this.isActive = true;
                            },
                        },
                    },
                    'sw-sidebar-collapse': {
                        template: '<div class="sw-sidebar-collapse"><slot name="header" /><slot name="content" /></div>',
                    },
                    'sw-text-field': true,
                    'sw-select-field': true,
                    'sw-cms-block-config': true,
                    'sw-cms-block-layout-config': true,
                    'sw-cms-section-config': true,
                    'sw-context-button': true,
                    'sw-context-menu-item': true,
                    'sw-cms-sidebar-nav-element': true,
                    'sw-entity-single-select': true,
                    'sw-modal': true,
                    'sw-checkbox-field': true,
                    'sw-cms-visibility-config': {
                        template: '<div class="sw-cms-visibility-config"></div>',
                        props: ['visibility'],
                    },
                    'sw-product-variant-info': true,
                    'sw-select-result': true,
                    'sw-empty-state': true,
                },
                provide: {
                    acl: {
                        can: (identifier) => {
                            if (!identifier) {
                                return true;
                            }

                            return privileges.includes(identifier);
                        },
                    },
                    repositoryFactory: {
                        create: () => ({
                            create: () => {
                                const mockCollection = [];
                                mockCollection.add = function add(e) {
                                    this.push(e);
                                };
                                return {
                                    id: null,
                                    slots: mockCollection,
                                };
                            },
                            save: () => {},
                        }),
                    },
                    cmsBlockFavorites: {
                        isFavorite() {
                            return false;
                        },
                    },
                    cmsService: {
                        getCmsBlockRegistry: () => {
                            return (
                                cmsBlockRegistry ?? {
                                    image: {
                                        name: 'image',
                                        label: 'sw-cms.blocks.image.image.label',
                                        category: 'image',
                                        component: 'sw-cms-block-image',
                                        previewComponent: 'sw-cms-preview-image',
                                        defaultConfig: {
                                            marginBottom: '20px',
                                            marginTop: '20px',
                                            marginLeft: '20px',
                                            marginRight: '20px',
                                            sizingMode: 'boxed',
                                        },
                                        slots: {
                                            image: {
                                                type: 'image',
                                                default: {
                                                    config: {
                                                        displayMode: {
                                                            source: 'static',
                                                            value: 'standard',
                                                        },
                                                    },
                                                    data: {
                                                        media: {
                                                            value: 'preview_mountain_large.webp',
                                                            source: 'default',
                                                        },
                                                    },
                                                },
                                            },
                                        },
                                    },
                                }
                            );
                        },
                        isBlockAllowedInPageType: (name, currentPageType) => name.startsWith(currentPageType),
                    },
                    cmsPageTypeService: {
                        getTypes: () => {
                            return [
                                {
                                    name: CMS.PAGE_TYPES.SHOP,
                                },
                                {
                                    name: CMS.PAGE_TYPES.LANDING,
                                },
                                {
                                    name: CMS.PAGE_TYPES.LISTING,
                                },
                                {
                                    name: CMS.PAGE_TYPES.PRODUCT_DETAIL,
                                },
                            ];
                        },
                    },
                },
            },
        },
    );
}

describe('module/sw-cms/component/sw-cms-sidebar', () => {
    beforeEach(() => {
        global.activeAclRoles = [];
    });

    const showDefaultLayoutSelectionDataProvider = [
        [
            'show the default layout selection, when "product_list" page is no default layout',
            {
                pageType: CMS.PAGE_TYPES.LISTING,
                isDefaultLayout: false,
                expectedSelectionCount: 1,
            },
        ],
        [
            'show the default layout selection, when "product_detail" page is no default layout',
            {
                pageType: CMS.PAGE_TYPES.PRODUCT_DETAIL,
                isDefaultLayout: false,
                expectedSelectionCount: 1,
            },
        ],
        [
            'not show the default layout selection, when "product_list" page is already a default layout',
            {
                pageType: CMS.PAGE_TYPES.LISTING,
                isDefaultLayout: true,
                expectedSelectionCount: 0,
            },
        ],
        [
            'not show the default layout selection, when "product_detail" page is already a default layout',
            {
                pageType: CMS.PAGE_TYPES.PRODUCT_DETAIL,
                isDefaultLayout: true,
                expectedSelectionCount: 0,
            },
        ],
        [
            'not show the default layout selection, when page is "landingpage" (isDefaultLayout = false)',
            {
                pageType: CMS.PAGE_TYPES.LANDING,
                isDefaultLayout: false,
                expectedSelectionCount: 0,
            },
        ],
        [
            'not show the default layout selection, when page is "landingpage" (isDefaultLayout = true)',
            {
                pageType: CMS.PAGE_TYPES.LANDING,
                isDefaultLayout: true,
                expectedSelectionCount: 0,
            },
        ],
    ];
    it.each(showDefaultLayoutSelectionDataProvider)('should %s', async (caseName, testData) => {
        const wrapper = await createWrapper({ cmsBlockRegistry: null }, testData.pageType);

        await wrapper.setProps({
            isDefaultLayout: testData.isDefaultLayout,
        });
        await flushPromises();

        const defaultLayoutSelection = wrapper.findAll('.sw-cms-sidebar__layout-set-as-default-content');
        expect(defaultLayoutSelection).toHaveLength(testData.expectedSelectionCount);
    });

    it('should show the default layout selection with sufficient privileges', async () => {
        const wrapper = await createWrapper();

        const defaultLayoutSelection = wrapper.find('.sw-cms-sidebar__layout-set-as-default-content');
        expect(defaultLayoutSelection).toBeTruthy();
    });

    const defaultLayoutSelectionDataProvider = [
        ['no privileges', []],
        ['only read', ['system_config:read']],
        ['only update', ['system_config:update']],
        ['only create', ['system_config:create']],
        ['only delete', ['system_config:delete']],
        ['read + update', ['system_config:read', 'system_config:update']],
        ['read + create', ['system_config:read', 'system_config:create']],
        ['read + delete', ['system_config:read', 'system_config:delete']],
        ['update + create', ['system_config:update', 'system_config:create']],
        ['update + delete', ['system_config:update', 'system_config:delete']],
        ['create + delete', ['system_config:create', 'system_config:delete']],
        ['read + update + create', ['system_config:read', 'system_config:update', 'system_config:create']],
        ['read + update + delete', ['system_config:read', 'system_config:update', 'system_config:delete']],
        ['read + create + delete', ['system_config:read', 'system_config:create', 'system_config:delete']],
        ['update + create + delete', ['system_config:update', 'system_config:create', 'system_config:delete']],
    ];
    it.each(defaultLayoutSelectionDataProvider)(
        'should not show the default layout selection with insufficient privileges. [Case: %s]',
        async (caseName, testedPrivileges) => {
            const wrapper = await createWrapper({ cmsBlockRegistry: null }, CMS.PAGE_TYPES.LISTING, testedPrivileges);

            const defaultLayoutSelection = wrapper.findAll('.sw-cms-sidebar__layout-set-as-default-content');
            expect(defaultLayoutSelection).toHaveLength(0);
        },
    );

    it('disable all sidebar items', async () => {
        const wrapper = await createWrapper();
        await wrapper.setProps({
            disabled: true,
        });

        await flushPromises();

        const sidebarItems = wrapper.findAllComponents('.sw-sidebar-item');
        expect(sidebarItems).toHaveLength(5);

        sidebarItems.forEach((sidebarItem) => {
            expect(sidebarItem.props('disabled')).toBe(true);
        });
    });

    it('enable all sidebar items', async () => {
        const wrapper = await createWrapper();

        const sidebarItems = wrapper.findAllComponents('.sw-sidebar-item');
        expect(sidebarItems).toHaveLength(5);

        sidebarItems.forEach((sidebarItem) => {
            expect(sidebarItem.props('disabled')).toBeFalsy();
        });
    });

    it('should correctly adjust the sectionId when drag sorting', async () => {
        const wrapper = await createWrapper();

        await flushPromises();

        const blockDrag = {
            block: getBlockData(0, '1a2b'),
            sectionIndex: 0,
            position: 0,
        };
        const blockDrop = {
            block: getBlockData(3, '7gh8'),
            sectionIndex: 0,
        };

        wrapper.vm.onBlockDragSort(blockDrag, blockDrop, true);

        const sections = wrapper.vm.page.sections;
        expect(Array.from(sections[0].blocks.getIds())).toStrictEqual([
            '3cd4',
            '5ef6',
            '7gh8',
            '1a2b',
        ]);
        expect(Array.from(sections[1].blocks.getIds())).toStrictEqual(['abcd']);

        sections[0].blocks.forEach((block, index) => {
            expect(block.position).toBe(index);
        });
    });

    it('should correctly adjust the sectionId when drag sorting (cross section)', async () => {
        const wrapper = await createWrapper();

        const blockDrag = {
            block: getBlockData(0, '1a2b'),
            sectionIndex: 0,
        };
        const blockDrop = {
            block: getBlockData(2, '7gh8'),
            sectionIndex: 1,
        };

        wrapper.vm.onBlockDragSort(blockDrag, blockDrop, true);

        const sections = wrapper.vm.page.sections;
        expect(Array.from(sections[0].blocks.getIds())).toStrictEqual(['3cd4', '5ef6', '7gh8']);
        expect(Array.from(sections[1].blocks.getIds())).toStrictEqual(['abcd', '1a2b']);

        sections[0].blocks.forEach((block, index) => {
            expect(block.position).toBe(index);
        });

        sections[1].blocks.forEach((block, index) => {
            expect(block.position).toBe(index);
        });

        expect(Array.from(sections[0]._origin.blocks.getIds())).toStrictEqual(['3cd4', '5ef6', '7gh8']);

        expect(blockDrag.block.sectionId).toBe('2222');
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/issues/12001
     */
    it('should not duplicate a block when dragging across multiple sections', async () => {
        const wrapper = await createWrapper();

        wrapper.vm.page.sections.push(
            new Entity('3333', 'section', {
                type: 'sidebar',
                blocks: getBlockCollection([]),
            }),
            new Entity('4444', 'section', {
                type: 'sidebar',
                blocks: getBlockCollection([]),
            }),
            new Entity('5555', 'section', {
                type: 'sidebar',
                blocks: getBlockCollection([]),
            }),
        );

        const blockDrag = {
            block: getBlockData(0, '1a2b'),
            sectionIndex: 0,
        };

        wrapper.vm.onBlockDragSort(
            blockDrag,
            {
                block: getBlockData(0, 'drop-target-1'),
                sectionIndex: 2,
            },
            true,
        );
        wrapper.vm.onBlockDragSort(
            blockDrag,
            {
                block: getBlockData(0, 'drop-target-2'),
                sectionIndex: 4,
            },
            true,
        );

        const sections = wrapper.vm.page.sections;
        const sectionsContainingBlock = sections.filter((section) => section.blocks.has('1a2b'));

        expect(sectionsContainingBlock).toHaveLength(1);
        expect(sectionsContainingBlock[0].id).toBe('5555');
    });

    it('should stop prompting a warning when entering the navigator, when "Do not remind me" option has been checked once', async () => {
        const wrapper = await createWrapper();

        // Check initial state of modal and localStorage
        expect(localStorage.getItem('cmsNavigatorDontRemind')).toBeFalsy();
        expect(wrapper.vm.showSidebarNavigatorModal).toBe(false);

        // Open the configuration modal
        wrapper.vm.$refs.blockNavigator.isActive = true;
        wrapper.vm.onSidebarNavigatorClick();
        expect(wrapper.vm.showSidebarNavigatorModal).toBe(true);

        // Check "don't remind me" and confirm the modal
        wrapper.vm.navigatorDontRemind = true;
        wrapper.vm.onSidebarNavigationConfirm();
        expect(localStorage.getItem('cmsNavigatorDontRemind')).toBe('true');
        expect(wrapper.vm.showSidebarNavigatorModal).toBe(false);

        // Close the sidebar
        wrapper.vm.$refs.blockNavigator.isActive = false;

        // Reopen the blockNavigator, to see that the modal won't be triggered

        wrapper.vm.$refs.blockNavigator.isActive = true;
        wrapper.vm.onSidebarNavigatorClick();
        expect(localStorage.getItem('cmsNavigatorDontRemind')).toBe('true');
        expect(wrapper.vm.showSidebarNavigatorModal).toBe(false);
    });

    it('should continue prompting a warning when entering the navigator, when "Do not remind me" option has not been checked once', async () => {
        const wrapper = await createWrapper();

        // Check initial state of modal and localStorage
        expect(localStorage.getItem('cmsNavigatorDontRemind')).toBeFalsy();
        expect(wrapper.vm.showSidebarNavigatorModal).toBe(false);

        // Open the configuration modal
        wrapper.vm.$refs.blockNavigator.isActive = true;
        wrapper.vm.onSidebarNavigatorClick();
        expect(wrapper.vm.showSidebarNavigatorModal).toBe(true);

        // Uncheck "don't remind me" and confirm the modal
        wrapper.vm.navigatorDontRemind = false;
        wrapper.vm.onSidebarNavigationConfirm();
        expect(localStorage.getItem('cmsNavigatorDontRemind')).toBeFalsy();
        expect(wrapper.vm.showSidebarNavigatorModal).toBe(false);

        // Close the sidebar
        wrapper.vm.$refs.blockNavigator.isActive = false;

        // Reopen the blockNavigator, to see that the modal will still be triggered
        wrapper.vm.$refs.blockNavigator.isActive = true;
        wrapper.vm.onSidebarNavigatorClick();
        expect(localStorage.getItem('cmsNavigatorDontRemind')).toBeFalsy();
        expect(wrapper.vm.showSidebarNavigatorModal).toBe(true);
    });

    it('should fire event to open layout assignment modal', async () => {
        const wrapper = await createWrapper();

        wrapper.findComponent('.sw-cms-sidebar__layout-assignment-open').vm.$emit('click');

        await flushPromises();

        expect(wrapper.emitted('open-layout-assignment')).toBeTruthy();
    });

    it('should show tooltip and disable layout type select when page type is product detail', async () => {
        const wrapper = await createWrapper();

        await wrapper.setProps({
            page: {
                ...wrapper.props().page,
                type: CMS.PAGE_TYPES.PRODUCT_DETAIL,
            },
        });

        await flushPromises();

        const layoutTypeSelect = wrapper.findComponent(
            '.mt-select[tooltip-message="sw-cms.detail.tooltip.cannotSelectProductPageLayout"]',
        );

        expect(layoutTypeSelect.attributes()['tooltip-message']).toBe('sw-cms.detail.tooltip.cannotSelectProductPageLayout');

        expect(layoutTypeSelect.props().disabled).toBe(true);
    });

    it('should hide tooltip and enable layout type select when page type is not product detail', async () => {
        const wrapper = await createWrapper();

        await wrapper.setProps({
            page: {
                ...wrapper.props().page,
                type: CMS.PAGE_TYPES.SHOP,
            },
        });

        await flushPromises();

        const layoutTypeSelect = wrapper.findComponent(
            '.mt-select[tooltip-message="sw-cms.detail.tooltip.cannotSelectProductPageLayout"]',
        );
        await layoutTypeSelect.find('input').trigger('click');
        const productPageOption = wrapper.findComponent('[data-testid="mt-select-option--product_detail"]');

        expect(layoutTypeSelect.props().disabled).toBe(false);
        expect(productPageOption.props().disabled).toBe(true);
    });

    it('should emit open-layout-set-as-default when clicking on set as default', async () => {
        global.activeAclRoles = [
            'system_config:read',
            'system_config:update',
            'system_config:delete',
            'system_config:create',
        ];

        const wrapper = await createWrapper();

        wrapper.findComponent('.sw-cms-sidebar__layout-set-as-default-open').vm.$emit('click');

        expect(wrapper.emitted('open-layout-set-as-default')).toStrictEqual([[]]);
    });

    it('should filter blocks based on pageType, category and visibility', async () => {
        const wrapper = await createWrapper({
            cmsBlockRegistry: {
                product_list_block: {
                    name: 'product_list_block',
                    category: 'text',
                    hidden: false,
                },
                listing_block: {
                    name: 'listing_block',
                    category: 'text',
                    hidden: false,
                },
                product_list_hidden_block: {
                    name: 'product_list_hidden_block',
                    category: 'text',
                    hidden: true,
                },
                product_list_different_category: {
                    name: 'product_list_different_category',
                    category: 'product',
                    hidden: false,
                },
            },
        });

        await flushPromises();

        expect(wrapper.vm.cmsBlocksBySelectedBlockCategory.map((block) => block.name)).toStrictEqual(['product_list_block']);
    });

    it('should render also new block types', async () => {
        const wrapper = await createWrapper({
            cmsBlockRegistry: {
                product_list_block: {
                    name: 'product_list_block',
                    category: 'text',
                    hidden: false,
                },
                listing_block: {
                    name: 'listing_block',
                    category: 'text',
                    hidden: false,
                },
                product_list_hidden_block: {
                    name: 'product_list_hidden_block',
                    category: 'text',
                    hidden: true,
                },
                completely_different_catagory_block: {
                    name: 'completely_different_catagory_block',
                    category: 'completely_different_category',
                    hidden: false,
                },
            },
        });

        await flushPromises();

        const layoutTypeSelect = wrapper.findComponent('.sw-cms-sidebar__block-overview .mt-select');
        await layoutTypeSelect.find('input').trigger('click');
        const newBlockCategory = wrapper.findComponent('[data-testid="mt-select-option--completely_different_category"]');

        expect(newBlockCategory.exists()).toBeTruthy();
        expect(newBlockCategory.text()).toBe('apps.sw-cms.detail.label.blockCategory.completely_different_category');
    });

    it('should allow editing of the visibility setting of blocks', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.findComponent('.sw-cms-sidebar__visibility-config-block').props('visibility')).toStrictEqual({
            desktop: true,
            mobile: true,
            tablet: true,
        });
        wrapper.findComponent('.sw-cms-sidebar__visibility-config-block').vm.$emit('visibility-change', 'desktop', false);
        await flushPromises();

        expect(wrapper.vm.selectedBlock.visibility).toStrictEqual({
            desktop: false,
            tablet: true,
            mobile: true,
        });
    });

    it('should allow editing of the visibility setting of sections', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.findComponent('.sw-cms-sidebar__visibility-config-section').props('visibility')).toStrictEqual({
            desktop: true,
            mobile: true,
            tablet: true,
        });
        wrapper.findComponent('.sw-cms-sidebar__visibility-config-section').vm.$emit('visibility-change', 'desktop', false);
        await flushPromises();

        expect(wrapper.vm.selectedSection.visibility).toStrictEqual({
            desktop: false,
            tablet: true,
            mobile: true,
        });
    });

    it('should apply default data when dropping new elements', async () => {
        const wrapper = await createWrapper();

        const dragData = {
            block: {
                name: 'image',
                label: 'sw-cms.blocks.image.image.label',
                category: 'image',
                component: 'sw-cms-block-image',
                previewComponent: 'sw-cms-preview-image',
                defaultConfig: {
                    marginBottom: '20px',
                    marginTop: '20px',
                    marginLeft: '20px',
                    marginRight: '20px',
                    sizingMode: 'boxed',
                },
                slots: {
                    image: {
                        type: 'image',
                        default: {
                            config: {
                                displayMode: {
                                    source: 'static',
                                    value: 'standard',
                                },
                            },
                            data: {
                                media: {},
                            },
                        },
                    },
                },
            },
        };

        const dropData = {
            dropIndex: 0,
            section: {
                position: 0,
            },
            sectionPosition: 'main',
        };

        wrapper.vm.onBlockStageDrop(dragData, dropData);

        const expectedData = {
            id: null,
            slots: [
                {
                    id: null,
                    blockId: null,
                    slot: 'image',
                    slots: [],
                    type: 'image',
                    config: {
                        displayMode: {
                            source: 'static',
                            value: 'standard',
                        },
                        media: {
                            value: 'preview_mountain_large.webp',
                            source: 'default',
                        },
                    },
                    data: {
                        media: {
                            value: 'preview_mountain_large.webp',
                            source: 'default',
                        },
                    },
                },
            ],
            type: 'image',
            visibility: {
                desktop: true,
                tablet: true,
                mobile: true,
            },
            position: 0,
            sectionPosition: 'main',
            marginBottom: '20px',
            marginTop: '20px',
            marginLeft: '20px',
            marginRight: '20px',
            sizingMode: 'boxed',
        };

        expect(JSON.parse(JSON.stringify(wrapper.vm.page.sections[0].blocks[0]))).toStrictEqual(expectedData);
    });

    /**
     * Dropped blocks of the same type shared the default slot data of the block registry.
     * Choosing an image in one block set it in the others,
     * and blocks dropped afterwards got no default image and the layout could not be saved.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23826
     */
    describe('default slot data of dropped blocks', () => {
        const defaultMedia = { value: 'preview_mountain_large.webp', source: 'default' };

        async function setup() {
            const cmsBlockRegistry = {
                image: {
                    name: 'image',
                    defaultConfig: {},
                    slots: {
                        image: { type: 'image', default: { config: {}, data: { media: { ...defaultMedia } } } },
                    },
                },
            };
            const wrapper = await createWrapper({ cmsBlockRegistry });
            // eslint-disable-next-line sw-test-rules/no-vm-access -- the drop handler is called by the v-draggable directive of the stage, which this spec does not mount
            const { onBlockStageDrop } = wrapper.vm;

            return {
                cmsBlockRegistry,
                dropImageBlock() {
                    onBlockStageDrop(
                        { block: { name: 'image' } },
                        {
                            dropIndex: 0,
                            section: { position: 0 },
                            sectionPosition: 'main',
                        },
                    );

                    return wrapper.props('page').sections[0].blocks[0];
                },
            };
        }

        function chooseImage(block) {
            block.slots[0].config.media.value = 'some-media-id';
            block.slots[0].config.media.source = 'static';
        }

        /** @regression */
        it('should not share default slot data between dropped blocks', async () => {
            const { cmsBlockRegistry, dropImageBlock } = await setup();
            const firstBlock = dropImageBlock();
            const secondBlock = dropImageBlock();

            chooseImage(firstBlock);

            expect(secondBlock.slots[0].config.media).toStrictEqual(defaultMedia);
            expect(cmsBlockRegistry.image.slots.image.default.data.media).toStrictEqual(defaultMedia);
        });

        /** @regression */
        it('should apply default slot data to blocks dropped after an image was chosen', async () => {
            const { dropImageBlock } = await setup();

            chooseImage(dropImageBlock());
            const laterBlock = dropImageBlock();

            expect(laterBlock.slots[0].config.media).toStrictEqual(defaultMedia);
        });
    });

    /**
     * Clicking a section's Settings opened layout settings and threw an error.
     * @regression
     * @see https://github.com/shopware/shopware/pull/3797
     */
    it('should open section settings when clicking settings in section context menu', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.vm.$refs.itemConfigSidebar.isActive).toBeFalsy();
        expect(wrapper.vm.selectedSection.id).toBe('1111');

        wrapper.findComponent('#sw-cms-sidebar__section-2222 .sw-cms-sidebar__navigator-section-settings').vm.$emit('click');

        expect(wrapper.vm.$refs.itemConfigSidebar.isActive).toBeTruthy();
        expect(wrapper.vm.selectedSection.id).toBe('2222');
    });

    /**
     * Blocks moved between sections were not saved, causing errors when deleting a section.
     * @regression
     * @see https://github.com/shopware/shopware/issues/12423
     */
    it('should emit page-save when aborting block drop', async () => {
        const wrapper = await createWrapper();

        // Prepare drag data: block being dragged from section index 0
        const dragData = {
            block: getBlockData(0, 'dropAbortBlock'),
            sectionIndex: 0,
        };

        // Prepare drop data: abort drop into a different section index
        const dropData = {
            block: getBlockData(0, 'dropAbortBlock'),
            sectionIndex: 1,
            dropIndex: 0,
            section: null,
            sectionPosition: '',
        };

        wrapper.vm.onBlockDropAbort(dragData, dropData);
        expect(wrapper.emitted('page-save')).toBeTruthy();
    });

    it('should preserve app-renderer type and customFields when dropping an app block', async () => {
        const appBlockConfig = {
            name: 'app-renderer-probe-block',
            label: 'Probe block',
            category: 'text',
            component: 'sw-cms-block-app-renderer',
            previewComponent: 'sw-cms-block-app-preview-renderer',
            defaultConfig: {
                type: 'app-renderer',
                customFields: {
                    appBlockName: 'probe-block',
                    slotLayout: {
                        grid: 'auto / auto',
                    },
                },
            },
            slots: {},
        };

        const wrapper = await createWrapper({
            cmsBlockRegistry: {
                'app-renderer-probe-block': appBlockConfig,
            },
        });

        const dragData = {
            block: appBlockConfig,
        };

        const dropData = {
            dropIndex: 0,
            section: {
                position: 0,
            },
            sectionPosition: 'main',
        };

        wrapper.vm.onBlockStageDrop(dragData, dropData);

        const droppedBlock = wrapper.vm.page.sections[0].blocks[0];
        expect(droppedBlock.type).toBe('app-renderer');
        expect(droppedBlock.customFields).toStrictEqual({
            appBlockName: 'probe-block',
            slotLayout: {
                grid: 'auto / auto',
            },
        });
    });
});
