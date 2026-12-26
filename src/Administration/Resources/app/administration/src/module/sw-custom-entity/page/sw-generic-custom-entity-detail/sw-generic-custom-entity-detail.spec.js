import { mount } from '@vue/test-utils';
import { reactive } from 'vue';

import swGenericCustomEntityDetail from 'src/module/sw-custom-entity/page/sw-generic-custom-entity-detail';
import 'src/app/component/base/sw-button-process';

/**
 * @sw-package framework
 */

Shopware.Component.register('sw-generic-custom-entity-detail', swGenericCustomEntityDetail);

const testEntityName = 'custom_test_entity';
const testEntityCreateId = 'new-id';
const testEntityData = {
    id: 'some-id',
    title: 'some-title',
    description: 'some-description',
    swCmsPageId: 'CMS-PAGE-ID-MOCK',
    swSlotConfig: {
        'SLOT-ID-MOCK': 'TEXT-OVERRIDE-MOCK',
    },
    swSeoMetaTitle: 'SEO-META-TITLE-MOCK',
    swSeoMetaDescription: 'SEO-META-DESCRIPTION-MOCK',
    swSeoUrl: 'SEO-URL-MOCK',
    swOgTitle: 'OG-TITLE-MOCK',
    swOgDescription: 'OG-DESCRIPTION-MOCK',
    swOgImageId: 'OG-IMAGE-ID-MOCK',
    position: 10,
};

const customEntityDefinition = {
    entity: testEntityName,
    properties: {
        id: {
            type: 'string',
        },
        title: {
            type: 'string',
        },
        description: {
            type: 'string',
        },
        position: {
            type: 'int',
        },
    },
    flags: {
        'admin-ui': {
            color: 'some-hex-color',
            detail: {
                tabs: [
                    {
                        name: 'main',
                        cards: [
                            {
                                name: 'general',
                                fields: [
                                    {
                                        ref: 'title',
                                    },
                                    {
                                        ref: 'description',
                                    },
                                    {
                                        ref: 'position',
                                    },
                                ],
                            },
                            {
                                name: 'useless',
                                fields: [
                                    {
                                        ref: 'description',
                                    },
                                    {
                                        ref: 'position',
                                    },
                                ],
                            },
                        ],
                    },
                    {
                        name: 'secondary',
                        cards: [
                            {
                                name: 'secondary-useless',
                                fields: [
                                    {
                                        ref: 'position',
                                    },
                                ],
                            },
                        ],
                    },
                ],
            },
        },
        'cms-aware': true,
    },
};

const customEntityRepository = {
    create: () => ({
        ...testEntityData,
        id: testEntityCreateId,
    }),
    get: async (id) => {
        if (id === 'some-id') {
            return testEntityData;
        }

        throw new Error(`Mocked entity for id "${id}" not found`);
    },
    save: () => Promise.resolve(),
};

async function createWrapper({
    activeTab = 'main',
    routeId = null,
    entityName = testEntityName,
    featureActive = false,
    route = null,
    router = null,
    getDefinitionByName = (name) => (name === testEntityName ? customEntityDefinition : undefined),
} = {}) {
    return mount(await Shopware.Component.build('sw-generic-custom-entity-detail'), {
        data() {
            return {
                activeTab,
            };
        },
        global: {
            stubs: {
                'sw-page': {
                    template:
                        '<div class="sw-page"><slot name="search-bar"/><slot name="smart-bar-header" /><slot name="smart-bar-actions"/><slot name="language-switch" /><slot name="content"/></div>',
                },
                'sw-search-bar': {
                    template: '<div class="sw-search-bar"></div>',
                    props: ['initial-search-type', 'initial-search'],
                },
                'sw-card-view': {
                    template: '<div class="sw-card-view"><slot></slot></div>',
                },
                'mt-card': {
                    template: '<div class="mt-card"><slot></slot></div>',
                },
                'sw-tabs': {
                    template: `<div class="sw-tabs"><slot></slot><slot name="content" active="${activeTab}"></slot></div>`,
                },
                'sw-tabs-item': {
                    template: '<div class="sw-tabs-item"><slot></slot></div>',
                },
                'mt-tabs': {
                    name: 'mt-tabs',
                    emits: ['new-item-active'],
                    props: {
                        defaultItem: {
                            type: String,
                            required: false,
                            default: undefined,
                        },
                        items: {
                            type: Array,
                            required: true,
                        },
                        positionIdentifier: {
                            type: String,
                            required: true,
                        },
                        small: {
                            type: Boolean,
                            required: false,
                            default: undefined,
                        },
                    },
                    template: '<div class="mt-tabs"></div>',
                },
                'sw-button-process': {
                    template: '<div class="sw-button-process" @click="$emit(`click`)"></div>',
                },
                'sw-language-switch': {
                    template: '<div class="sw-language-switch"></div>',
                },
                'sw-custom-entity-input-field': {
                    template: '<input/>',
                },
                'sw-generic-cms-page-assignment': {
                    template: '<div class="sw-generic-cms-page-assignment"></div>',
                    props: ['cms-page-id', 'slot-overrides'],
                },
                'sw-generic-seo-general-card': {
                    template: '<div class="sw-generic-seo-general-card"></div>',
                    props: [
                        'seo-meta-title',
                        'seo-meta-description',
                        'seo-keywords',
                        'seo-url',
                    ],
                },
                'sw-generic-social-media-card': {
                    template: '<div class="sw-generic-social-media-card"></div>',
                    props: ['og-title', 'og-description', 'og-image-id'],
                },
            },
            provide: {
                customEntityDefinitionService: {
                    getDefinitionByName,
                },
                repositoryFactory: {
                    create(name) {
                        if (name === 'custom_test_entity') {
                            return customEntityRepository;
                        }

                        throw new Error(`Repository for ${name} is not mocked`);
                    },
                },
                feature: {
                    isActive: (feature) => feature === 'v6.8.0.0' && featureActive,
                },
            },
            mixins: [{ createNotificationError: jest.fn() }],
            mocks: {
                $route: route ?? {
                    params: {
                        entityName,
                        id: routeId,
                    },
                    meta: {
                        $module: {
                            icon: null,
                        },
                    },
                },
                ...(router ? { $router: router } : {}),
            },
        },
    });
}

const numberOfElementsDataProvider = [
    {
        activeTab: 'main',
        cardCount: 2,
        cards: [
            {
                name: 'general',
                fieldCount: 3,
                fields: [
                    {
                        ref: 'title',
                    },
                    {
                        ref: 'description',
                    },
                    {
                        ref: 'position',
                    },
                ],
            },
            {
                name: 'useless',
                fieldCount: 2,
                fields: [
                    {
                        ref: 'description',
                    },
                    {
                        ref: 'position',
                    },
                ],
            },
        ],
    },
    {
        activeTab: 'secondary',
        cardCount: 1,
        cards: [
            {
                name: 'secondary-useless',
                fieldCount: 1,
                fields: [
                    {
                        ref: 'position',
                    },
                ],
            },
        ],
    },
];

/**
 * @sw-package framework
 */
describe('module/sw-custom-entity/page/sw-generic-custom-entity-detail', () => {
    it('should render the correct number of tabs, tab-items and activeTabs with correct labels', async () => {
        const wrapper = await createWrapper();

        // Check 4 tab-items and tabs, one of them visible
        expect(wrapper.find('.sw-tabs').exists()).toBe(true);
        expect(wrapper.find('.mt-tabs').exists()).toBe(false);

        const tabItems = wrapper.findAll('.sw-generic-custom-entity-detail__tab-item');
        expect(tabItems).toHaveLength(4);
        expect(tabItems.at(0).text()).toBe('custom_test_entity.tabs.main');
        expect(tabItems.at(1).text()).toBe('custom_test_entity.tabs.secondary');
        expect(tabItems.at(2).text()).toBe('sw-custom-entity.detail.tabs.layout');
        expect(tabItems.at(3).text()).toBe('sw-custom-entity.detail.tabs.seo');
        expect(wrapper.findAll('.sw-generic-custom-entity-detail__tab')).toHaveLength(1);
    });

    it('should render mt-tabs with the expected items when the feature is active', async () => {
        const wrapper = await createWrapper({
            activeTab: null,
            featureActive: true,
        });

        const mtTabs = wrapper.getComponent({ name: 'mt-tabs' });

        expect(wrapper.find('.sw-tabs').exists()).toBe(false);
        expect(mtTabs.props('positionIdentifier')).toBe('sw-generic-custom-entity-detail-tabs');
        expect(mtTabs.props('small')).toBe(false);
        expect(mtTabs.props('defaultItem')).toBe('main');
        expect(mtTabs.props('items')).toStrictEqual([
            {
                label: 'custom_test_entity.tabs.main',
                name: 'main',
            },
            {
                label: 'custom_test_entity.tabs.secondary',
                name: 'secondary',
            },
            {
                label: 'sw-custom-entity.detail.tabs.layout',
                name: 'cms-aware-tab-layout',
            },
            {
                label: 'sw-custom-entity.detail.tabs.seo',
                name: 'cms-aware-tab-seo',
            },
        ]);
        expect(wrapper.findAll('.sw-generic-custom-entity-detail__tab-item')).toHaveLength(0);
        expect(wrapper.findAll('.sw-generic-custom-entity-detail__tab')).toHaveLength(1);
    });

    it('should update active content when mt-tabs emits a new active item', async () => {
        const wrapper = await createWrapper({
            activeTab: null,
            featureActive: true,
        });

        wrapper.getComponent({ name: 'mt-tabs' }).vm.$emit('new-item-active', 'secondary');
        await flushPromises();

        expect(wrapper.vm.activeTab).toBe('secondary');
        expect(wrapper.findAll('.sw-generic-custom-entity-detail__card')).toHaveLength(1);
        expect(wrapper.find('[title="custom_test_entity.cards.secondary-useless"]').exists()).toBe(true);
    });

    numberOfElementsDataProvider.forEach((data) => {
        it(`should render the correct number of cards and fields [activeTab="${data.activeTab}"]`, async () => {
            const wrapper = await createWrapper({ activeTab: data.activeTab });

            const cardElements = wrapper.findAll('.sw-generic-custom-entity-detail__card');
            expect(cardElements).toHaveLength(data.cardCount);

            // Check title and amount of children in each card
            data.cards.forEach((card, cardIndex) => {
                expect(wrapper.find(`[title="custom_test_entity.cards.${card.name}"]`).exists()).toBe(true);

                const fieldElements = cardElements.at(cardIndex).findAll('.sw-generic-custom-entity-detail__field');
                expect(fieldElements).toHaveLength(card.fieldCount);

                // Check title, placeholder & helpText of each field
                card.fields.forEach((field, fieldIndex) => {
                    const currentAttributes = fieldElements.at(fieldIndex).attributes();
                    expect(currentAttributes.label).toBe(`custom_test_entity.fields.${field.ref}`);
                    expect(currentAttributes.placeholder).toBe(`custom_test_entity.fields.${field.ref}Placeholder`);
                    expect(currentAttributes['help-text']).toBe(`custom_test_entity.fields.${field.ref}HelpText`);
                });
            });
        });
    });

    it('should create a new Entity, when no ID is given and be pushed to a detail page on save', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.vm.customEntityDataId).toBeNull();
        expect(wrapper.vm.customEntityData.id).toBe(testEntityCreateId);

        await wrapper.get('.sw-generic-custom-entity-detail__save-action').trigger('click');
        await flushPromises();

        expect(wrapper.vm.$router.push).toHaveBeenCalledWith({
            name: 'sw.custom.entity.detail',
            params: {
                id: testEntityCreateId,
            },
        });
    });

    it('should create a new Entity, when an ID is given via $route', async () => {
        const wrapper = await createWrapper({
            activeTab: 'main',
            routeId: testEntityData.id,
        });

        expect(wrapper.vm.customEntityDataId).toBe(testEntityData.id);

        await flushPromises();

        expect(wrapper.vm.customEntityData.id).toBe(testEntityData.id);
        expect(wrapper.vm.customEntityData.title).toBe(testEntityData.title);
        expect(wrapper.vm.customEntityData.description).toBe(testEntityData.description);
    });

    describe('route changes', () => {
        let getSpy;

        function createRoute(id) {
            return reactive({
                params: { entityName: testEntityName, id },
                meta: { $module: { icon: null } },
            });
        }

        beforeEach(() => {
            getSpy = jest
                .spyOn(customEntityRepository, 'get')
                .mockImplementation(async (id) => ({ ...testEntityData, id, title: `title-${id}` }));
        });

        afterEach(() => {
            getSpy.mockRestore();
        });

        it('should load the new entity when the route id changes', async () => {
            const saveSpy = jest.spyOn(customEntityRepository, 'save');
            const route = createRoute(testEntityData.id);
            const wrapper = await createWrapper({ route });
            await flushPromises();
            getSpy.mockClear();

            route.params.id = 'other-id';
            await flushPromises();

            expect(getSpy).toHaveBeenCalledTimes(1);
            expect(getSpy).toHaveBeenCalledWith('other-id');
            expect(wrapper.get('.sw-generic-custom-entity-detail__title').text()).toBe('title-other-id');

            wrapper.findComponent('.sw-generic-custom-entity-detail__save-action').vm.$emit('click');
            await flushPromises();

            expect(saveSpy).toHaveBeenCalledWith(expect.objectContaining({ id: 'other-id', title: 'title-other-id' }));
            saveSpy.mockRestore();
        });

        it('should load the entity again when the route entityName changes', async () => {
            const route = createRoute(testEntityData.id);
            const wrapper = await createWrapper({
                route,
                getDefinitionByName: () => customEntityDefinition,
            });
            await flushPromises();
            getSpy.mockClear();

            route.params.entityName = 'custom_other_entity';
            await flushPromises();

            expect(wrapper.findAll('.sw-generic-custom-entity-detail__tab-item').at(0).text()).toBe(
                'custom_other_entity.tabs.main',
            );
            expect(getSpy).toHaveBeenCalledTimes(1);
            expect(getSpy).toHaveBeenCalledWith(testEntityData.id);
        });

        it('should load the entity only once when saving a new entity pushes the detail route', async () => {
            const route = createRoute(undefined);
            const router = {
                push: jest.fn(async ({ params }) => {
                    route.params.id = params.id;
                }),
            };
            const wrapper = await createWrapper({ route, router });
            await flushPromises();

            expect(wrapper.get('.sw-generic-custom-entity-detail__title').text()).toBe(testEntityData.title);

            wrapper.findComponent('.sw-generic-custom-entity-detail__save-action').vm.$emit('click');
            await flushPromises();

            expect(router.push).toHaveBeenCalledWith({
                name: 'sw.custom.entity.detail',
                params: { id: testEntityCreateId },
            });
            expect(getSpy).toHaveBeenCalledTimes(1);
            expect(getSpy).toHaveBeenCalledWith(testEntityCreateId);
            expect(wrapper.get('.sw-generic-custom-entity-detail__title').text()).toBe(`title-${testEntityCreateId}`);
        });

        it('should load the entity only once when saving an existing entity', async () => {
            const route = createRoute(testEntityData.id);
            const router = { push: jest.fn() };
            const wrapper = await createWrapper({ route, router });
            await flushPromises();
            getSpy.mockClear();

            wrapper.findComponent('.sw-generic-custom-entity-detail__save-action').vm.$emit('click');
            await flushPromises();

            expect(router.push).not.toHaveBeenCalled();
            expect(getSpy).toHaveBeenCalledTimes(1);
            expect(getSpy).toHaveBeenCalledWith(testEntityData.id);
        });
    });

    it('should render the layout tab, pass in the cmsPageId and the cmsSlotOverrides and react to changes', async () => {
        const wrapper = await createWrapper({
            activeTab: 'cms-aware-tab-layout',
            routeId: testEntityData.id,
        });
        await flushPromises();

        const cmsAwareTab = wrapper.getComponent('.sw-generic-custom-entity-detail__tab-cms-aware');
        expect(cmsAwareTab.props('cmsPageId')).toBe(testEntityData.swCmsPageId);
        expect(cmsAwareTab.props('slotOverrides')).toStrictEqual(testEntityData.swSlotConfig);

        const mockCMSPageId = 'mockCMSPageId';
        const mockSlotOverrides = 'mockSlotOverride';

        cmsAwareTab.vm.$emit('update:cms-page-id', mockCMSPageId);
        cmsAwareTab.vm.$emit('update:slot-overrides', mockSlotOverrides);
        await flushPromises();

        expect(cmsAwareTab.props('cmsPageId')).toBe(mockCMSPageId);
        expect(cmsAwareTab.props('slotOverrides')).toStrictEqual(mockSlotOverrides);

        expect(wrapper.vm.customEntityData).toStrictEqual({
            ...testEntityData,
            swCmsPageId: mockCMSPageId,
            swSlotConfig: mockSlotOverrides,
        });
    });

    it('should create a new layout on the `create-layout` event', async () => {
        const wrapper = await createWrapper({
            activeTab: 'cms-aware-tab-layout',
            routeId: testEntityData.id,
        });
        await flushPromises();

        const cmsAwareTab = wrapper.getComponent('.sw-generic-custom-entity-detail__tab-cms-aware');
        cmsAwareTab.vm.$emit('create-layout');
        await flushPromises();

        expect(wrapper.vm.$router.push).toHaveBeenCalledWith({
            name: 'sw.cms.create',
            params: {
                id: testEntityData.id,
                type: testEntityName,
            },
        });
    });

    it('should render the sw-generic-seo-general-card and react to changes', async () => {
        const wrapper = await createWrapper({
            activeTab: 'cms-aware-tab-seo',
            routeId: testEntityData.id,
        });
        await flushPromises();

        const seoGeneralCard = wrapper.getComponent('.sw-generic-seo-general-card');

        expect(seoGeneralCard.props('seoKeywords')).toBeUndefined();
        expect(seoGeneralCard.props('seoMetaDescription')).toBe(testEntityData.swSeoMetaDescription);
        expect(seoGeneralCard.props('seoMetaTitle')).toBe(testEntityData.swSeoMetaTitle);
        expect(seoGeneralCard.props('seoUrl')).toBe(testEntityData.swSeoUrl);

        const mockSEOTitle = 'MOCK-SEO-TITLE';
        const mockSEOMetaDescription = 'MOCK-SEO-META-DESCRIPTION';
        const mockSEOUrl = 'MOCK-SEO-URL';

        seoGeneralCard.vm.$emit('update:seo-meta-title', mockSEOTitle);
        seoGeneralCard.vm.$emit('update:seo-meta-description', mockSEOMetaDescription);
        seoGeneralCard.vm.$emit('update:seo-url', mockSEOUrl);
        await flushPromises();

        expect(seoGeneralCard.props('seoKeywords')).toBeUndefined();
        expect(seoGeneralCard.props('seoMetaDescription')).toBe(mockSEOMetaDescription);
        expect(seoGeneralCard.props('seoMetaTitle')).toBe(mockSEOTitle);
        expect(seoGeneralCard.props('seoUrl')).toBe(mockSEOUrl);

        expect(wrapper.vm.customEntityData).toStrictEqual({
            ...testEntityData,
            swSeoMetaTitle: mockSEOTitle,
            swSeoMetaDescription: mockSEOMetaDescription,
            swSeoUrl: mockSEOUrl,
        });
    });

    it('should render the sw-generic-social-media-card and react to changes', async () => {
        const wrapper = await createWrapper({
            activeTab: 'cms-aware-tab-seo',
            routeId: testEntityData.id,
        });
        await flushPromises();

        const seoSocialMediaCard = wrapper.getComponent('.sw-generic-social-media-card');

        expect(seoSocialMediaCard.props('ogTitle')).toBe(testEntityData.swOgTitle);
        expect(seoSocialMediaCard.props('ogDescription')).toBe(testEntityData.swOgDescription);
        expect(seoSocialMediaCard.props('ogImageId')).toBe(testEntityData.swOgImageId);

        const mockOgTitle = 'MOCK-OG-TITLE';
        const mockOgDescription = 'MOCK-OG-META-DESCRIPTION';
        const mockOgImageId = 'MOCK-SEO-URL';

        seoSocialMediaCard.vm.$emit('update:og-title', mockOgTitle);
        seoSocialMediaCard.vm.$emit('update:og-description', mockOgDescription);
        seoSocialMediaCard.vm.$emit('update:og-image-id', mockOgImageId);
        await flushPromises();

        expect(seoSocialMediaCard.props('ogTitle')).toBe(mockOgTitle);
        expect(seoSocialMediaCard.props('ogDescription')).toBe(mockOgDescription);
        expect(seoSocialMediaCard.props('ogImageId')).toBe(mockOgImageId);

        expect(wrapper.vm.customEntityData).toStrictEqual({
            ...testEntityData,
            swOgTitle: mockOgTitle,
            swOgDescription: mockOgDescription,
            swOgImageId: mockOgImageId,
        });
    });

    it('should not break if an event is received before data is loaded', async () => {
        const entityName = 'some-entity-that-does-not-exist';
        console.error = jest.fn();

        const wrapper = await createWrapper({
            entityName: 'some-entity-that-does-not-exist',
        });

        expect(wrapper.vm.customEntityData).toBeNull();

        [
            'updateCmsPageId',
            'updateCmsSlotOverwrites',
            'updateSeoMetaTitle',
            'updateSeoMetaDescription',
            'updateSeoUrl',
            'updateOgTitle',
            'updateOgDescription',
            'updateOgImageId',
        ].forEach((eventHandler) => {
            wrapper.vm[eventHandler]('mock-value');
        });

        expect(wrapper.vm.customEntityData).toBeNull();
        expect(console.error).toHaveBeenCalledWith(new Error(`Custom entity repository for "${entityName}" not found`));
    });
});
