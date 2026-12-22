/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import 'src/module/sw-cms/mixin/sw-cms-state.mixin';

const { EntityCollection, Entity } = Shopware.Data;
const { CMS } = Shopware.Constants;

describe('module/sw-cms/component/sw-cms-sidebar (app blocks)', () => {
    it('should preserve app-renderer type and customFields when dropping an app block', async () => {
        localStorage.clear();
        Shopware.Store.unregister('cmsPage');
        Shopware.Store.register({
            id: 'cmsPage',
            state: () => ({
                isSystemDefaultLanguage: true,
                currentPageType: CMS.PAGE_TYPES.LISTING,
                selectedBlock: null,
                selectedSection: null,
            }),
        });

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

        const page = {
            sections: new EntityCollection(
                [],
                'sections',
                null,
                null,
                [
                    new Entity('1111', 'section', {
                        type: 'sidebar',
                        blocks: new EntityCollection([], 'blocks', null, null, []),
                    }),
                ],
            ),
            type: CMS.PAGE_TYPES.LISTING,
        };

        let capturedDraggable = null;

        await mount(
            await wrapTestComponent('sw-cms-sidebar', {
                sync: true,
            }),
            {
                props: {
                    page,
                },
                global: {
                    renderStubDefaultSlot: true,
                    directives: {
                        draggable: {
                            mounted(_el, binding) {
                                if (binding.value?.data?.block?.name === 'app-renderer-probe-block') {
                                    capturedDraggable = binding.value;
                                }
                            },
                        },
                        tooltip: {},
                    },
                    stubs: {
                        'sw-sidebar': true,
                        'sw-sidebar-item': {
                            template: '<div class="sw-sidebar-item"><slot /></div>',
                            props: ['disabled'],
                            methods: {
                                openContent() {},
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
                        'sw-cms-visibility-config': true,
                        'sw-product-variant-info': true,
                        'sw-select-result': true,
                        'sw-empty-state': true,
                        'sw-cms-block-app-preview-renderer': true,
                    },
                    provide: {
                        acl: {
                            can: () => true,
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
                            isFavorite: () => false,
                        },
                        cmsService: {
                            getCmsBlockRegistry: () => ({
                                'app-renderer-probe-block': appBlockConfig,
                            }),
                            getCmsElementRegistry: () => ({}),
                            getCmsBlockConfigByName: () => appBlockConfig,
                            isBlockAllowedInPageType: () => true,
                        },
                        cmsPageTypeService: {
                            getTypes: () => [
                                { name: CMS.PAGE_TYPES.LISTING },
                            ],
                        },
                        cmsDataResolverService: {},
                        systemConfigApiService: {
                            getValues: () => Promise.resolve({}),
                        },
                    },
                },
            },
        );

        expect(capturedDraggable).not.toBeNull();

        capturedDraggable.onDrop(capturedDraggable.data, {
            dropIndex: 0,
            section: {
                position: 0,
            },
            sectionPosition: 'main',
        });

        const droppedBlock = page.sections[0].blocks[0];
        expect(droppedBlock.type).toBe('app-renderer');
        expect(droppedBlock.customFields).toStrictEqual({
            appBlockName: 'probe-block',
            slotLayout: {
                grid: 'auto / auto',
            },
        });
    });
});
