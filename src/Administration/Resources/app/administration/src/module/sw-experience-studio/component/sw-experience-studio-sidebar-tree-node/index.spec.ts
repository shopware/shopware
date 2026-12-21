import { mount } from '@vue/test-utils';
import sidebarTreeNodeComponent from './index';
import { getContentElementLabelSegments } from '../../util/content-element-label.util';

jest.mock('../../util/content-element-label.util', () => ({
    getContentElementLabelSegments: jest.fn(),
    getInlineMappingPreviewText: () => null,
}));

const SYSTEM_LANGUAGE_ID = '2fbb5fe2e29a4d70aa5854ce7ce3e20b';

describe('module/sw-experience-studio/component/sw-experience-studio-sidebar-tree-node', () => {
    const computed = (sidebarTreeNodeComponent as unknown as { computed: Record<string, (...args: unknown[]) => unknown> })
        .computed;
    const methods = (sidebarTreeNodeComponent as unknown as { methods: Record<string, (...args: unknown[]) => unknown> })
        .methods;

    const labelMock = getContentElementLabelSegments as jest.Mock;

    beforeEach(() => {
        labelMock.mockReset();
        labelMock.mockReturnValue([{ kind: 'text', text: 'Label' }]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23932#discussion_r4961468908
     */
    it('labels the node using its language chain and the Administration type-label fallback', () => {
        const headline = [{ kind: 'text', text: 'Headline' }];
        labelMock.mockReturnValue(headline);
        const contentElement = {
            id: 'element-1',
            component: 'Sw:Content:Text',
        };
        const declaredProperties = {
            title: { translatable: true },
        };
        const textType = {
            properties: declaredProperties,
            previewProperty: 'title',
            label: 'Text',
            labelSnippet: 'element.text',
        };
        const elementTypeStore = {
            getByName: (name: string) => (name === 'Sw:Content:Text' ? textType : null),
        };

        expect(
            computed.labelSegments.call({
                contentElement,
                elementTypeStore,
                languageIdChain: ['german', 'parent'],
                typeLabel: 'Fließtext',
            }),
        ).toBe(headline);
        expect(labelMock).toHaveBeenCalledWith(contentElement, textType, ['german', 'parent'], {
            fallback: 'Fließtext',
            resolveMappingLabel: expect.any(Function) as unknown,
        });
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23932
     * @seeException Decided in this pull request: a raw mapping token in a row label tells an editor nothing,
     * so the label shows the readable name of the mapped field from the catalogue.
     */
    it('names the mapping tokens of the label through the mapping catalogue', () => {
        computed.labelSegments.call({
            contentElement: { id: 'element-1', component: 'Sw:Content:Text' },
            elementTypeStore: { getByName: () => null },
            languageIdChain: [SYSTEM_LANGUAGE_ID],
            typeLabel: 'Text',
            mappingCatalogues: { root: [{ path: 'product.name', label: 'mapping.productName' }], item: [] },
            $te: (key: string) => key === 'mapping.productName',
            $t: () => 'Product name',
        });
        const options = (labelMock.mock.calls as unknown[][])[0][3] as {
            resolveMappingLabel: (path: string, scope: string) => string;
        };
        const { resolveMappingLabel } = options;

        expect(resolveMappingLabel('product.name', 'root')).toBe('Product name');
        expect(resolveMappingLabel('category.name', 'root')).toBe('category.name');
    });

    /** @characterization */
    it('reads the label segments as one plain text', () => {
        expect(
            computed.label.call({
                labelSegments: [
                    { kind: 'text', text: 'Buy the ' },
                    { kind: 'mapping', text: 'Product name' },
                ],
            }),
        ).toBe('Buy the Product name');
    });

    it('labels the node without declared properties and type label when its type is not in the store', () => {
        const contentElement = {
            id: 'element-1',
            component: 'Sw:Content:Unknown',
        };

        computed.labelSegments.call({
            contentElement,
            elementTypeStore: { getByName: () => null },
            languageIdChain: [SYSTEM_LANGUAGE_ID],
            typeLabel: undefined,
        });

        expect(labelMock).toHaveBeenCalledWith(contentElement, null, [SYSTEM_LANGUAGE_ID], {
            fallback: undefined,
            resolveMappingLabel: expect.any(Function) as unknown,
        });
    });

    it('translates the element type label through Administration snippets', () => {
        const label = computed.typeLabel.call({
            contentElement: { component: 'Sw:Content:Text' },
            elementTypeStore: { getByName: () => ({ label: 'Text', labelSnippet: 'element.text' }) },
            $te: (key: string) => key === 'element.text',
            $t: () => 'Fließtext',
        });

        expect(label).toBe('Fließtext');
    });

    it('prevents drag events from reaching the draggable ancestor through control buttons', async () => {
        const dragListener = jest.fn();
        const getStore = jest.spyOn(Shopware.Store, 'get').mockReturnValue({
            getByName: () => ({
                slots: [
                    { name: 'content' },
                ],
            }),
        } as never);
        const wrapper = mount(sidebarTreeNodeComponent, {
            attachTo: document.body,
            props: {
                element: {
                    id: 'element-id',
                    component: 'Sw:Grid:Container',
                    slots: {
                        content: [],
                    },
                } as never,
                allowDragAndDrop: true,
            },
            global: {
                provide: {
                    acl: {
                        can: () => true,
                    },
                },
                directives: {
                    draggable: {
                        mounted(el: HTMLElement) {
                            el.addEventListener('mousedown', dragListener);
                            el.addEventListener('touchstart', dragListener);
                        },
                        unmounted(el: HTMLElement) {
                            el.removeEventListener('mousedown', dragListener);
                            el.removeEventListener('touchstart', dragListener);
                        },
                    },
                    droppable: {},
                },
                stubs: {
                    'mt-icon': true,
                },
            },
        });

        try {
            const duplicateButton = wrapper.get('.sw-experience-studio-sidebar-tree-node__actions button');

            await duplicateButton.trigger('mousedown');

            expect(dragListener).not.toHaveBeenCalled();

            for (const button of wrapper.findAll('button')) {
                await button.trigger('mousedown');
            }

            expect(dragListener).not.toHaveBeenCalled();

            await duplicateButton.trigger('touchstart');

            expect(dragListener).not.toHaveBeenCalled();

            for (const button of wrapper.findAll('button')) {
                await button.trigger('touchstart');
            }

            expect(dragListener).not.toHaveBeenCalled();

            await wrapper.get('.sw-experience-studio-sidebar-tree-node__element').trigger('mousedown');

            expect(dragListener).toHaveBeenCalledTimes(1);
        } finally {
            wrapper.unmount();
            getStore.mockRestore();
        }
    });

    it('uses configured type icon when available', () => {
        const vm = {
            contentElement: {
                component: 'Sw:Content:Text',
            },
            elementTypeStore: {
                getByName: jest.fn().mockReturnValue({
                    icon: 'regular-align-left',
                }),
            },
        };

        expect(computed.typeIcon.call(vm)).toBe('regular-align-left');
    });

    it('uses the declared Meteor icon independently of the illustration', () => {
        const vm = {
            contentElement: { component: 'Sw:Product:Manufacturer' },
            elementTypeStore: { getByName: () => ({ icon: 'regular-star', illustration: 'product-manufacturer' }) },
        };

        expect(computed.typeIcon.call(vm)).toBe('regular-star');
    });

    it('falls back to generic icon when no type icon exists', () => {
        const vm = {
            contentElement: {
                component: 'Sw:Content:Unknown',
            },
            elementTypeStore: {
                getByName: jest.fn().mockReturnValue({
                    icon: null,
                    illustration: 'product-manufacturer',
                }),
            },
        };

        expect(computed.typeIcon.call(vm)).toBe('bars-square-s');
    });

    it('includes defined but currently empty slots in tree entries', () => {
        const vm = {
            contentElement: {
                component: 'Sw:Grid:Container',
                slots: {},
            },
            elementTypeStore: {
                getByName: jest.fn().mockReturnValue({
                    slots: [
                        { name: 'content' },
                    ],
                }),
            },
            resolveAddBlockedReason: () => null,
            itemSource: null,
            $te: () => false,
            $t: (key: string) => key,
        };

        expect(computed.slotEntries.call(vm)).toEqual([
            {
                name: 'content',
                title: 'content',
                description: '',
                elements: [],
                addBlockedReason: null,
                repeatedOver: null,
                itemSource: null,
            },
        ]);
    });

    it('names the repeated collection by its property key when the type declares no title for it', () => {
        const vm = {
            contentElement: {
                component: 'Acme:Loop',
                slots: {},
            },
            elementTypeStore: {
                getByName: () => ({
                    properties: {},
                    slots: [
                        { name: 'entry', repeat: { over: 'entries', as: 'entry' } },
                    ],
                }),
            },
            resolveAddBlockedReason: () => null,
            $te: () => false,
            $t: (key: string) => key,
        };

        expect(computed.slotEntries.call(vm)).toEqual([
            expect.objectContaining({
                name: 'entry',
                repeatedOver: 'entries',
            }),
        ]);
    });

    it('names the repeated collection by its declared title when no snippet resolves', () => {
        const vm = {
            contentElement: {
                component: 'Acme:Loop',
                slots: {},
            },
            elementTypeStore: {
                getByName: () => ({
                    properties: {
                        entries: { title: 'Entries' },
                    },
                    slots: [
                        { name: 'entry', repeat: { over: 'entries', as: 'entry' } },
                    ],
                }),
            },
            resolveAddBlockedReason: () => null,
            $te: () => false,
            $t: (key: string) => key,
        };

        expect(computed.slotEntries.call(vm)).toEqual([
            expect.objectContaining({
                name: 'entry',
                repeatedOver: 'Entries',
            }),
        ]);
    });

    it('marks only the slot its type repeats per item', () => {
        const getStore = jest.spyOn(Shopware.Store, 'get').mockReturnValue({
            getByName: () => ({
                properties: {
                    listing: { title: 'Listing', titleSnippet: 'listing.title' },
                },
                slots: [
                    { name: 'product-grid', repeat: null },
                    { name: 'product-card', repeat: { over: 'listing', as: 'product' } },
                ],
            }),
        } as never);
        const wrapper = mount(sidebarTreeNodeComponent, {
            props: {
                element: {
                    id: 'listing-id',
                    component: 'Sw:Product:Listing',
                    slots: {},
                } as never,
            },
            global: {
                provide: {
                    acl: {
                        can: () => true,
                    },
                },
                mocks: {
                    $te: (key: string) => key === 'listing.title',
                    $t: (key: string, params?: Record<string, string>) => {
                        if (key === 'listing.title') {
                            return 'Produktliste';
                        }

                        return params ? `${key} ${JSON.stringify(params)}` : key;
                    },
                },
                directives: {
                    draggable: {},
                    droppable: {},
                },
                stubs: {
                    'mt-icon': true,
                },
            },
        });

        try {
            const headers = wrapper.findAll('.sw-experience-studio-sidebar-tree-node__slot-header');
            expect(headers).toHaveLength(2);
            expect(headers[0].find('.sw-experience-studio-sidebar-tree-node__slot-repeat').exists()).toBe(false);

            const repeatHint = headers[1].get('.sw-experience-studio-sidebar-tree-node__slot-repeat');
            expect(repeatHint.get('svg').attributes('aria-hidden')).toBe('true');
            expect(repeatHint.get('span[aria-hidden="true"]').text()).toBe(
                'sw-experience-studio.detail.sidebarTree.repeatedSlot',
            );
            expect(repeatHint.get('.visually-hidden').text()).toBe(
                'sw-experience-studio.detail.sidebarTree.repeatedSlotHint {"over":"Produktliste"}',
            );
            expect(repeatHint.attributes('aria-describedby')).toBeDefined();
        } finally {
            wrapper.unmount();
            getStore.mockRestore();
        }
    });

    it('emits move payload when dropping an element into a slot', () => {
        const $emit = jest.fn();
        const vm = {
            $emit,
            resetDragState: jest.fn(),
        };

        methods.onDropElement.call(
            vm,
            { elementId: 'element-id' },
            { newParentElementId: 'parent-id', newSlotName: 'main', newIndex: 2 },
        );

        expect($emit).toHaveBeenCalledWith('move-element', {
            elementId: 'element-id',
            newParentElementId: 'parent-id',
            newSlotName: 'main',
            newIndex: 2,
        });
    });

    it('includes the entire nested subtree in drag data in layout order', () => {
        const dragConfig = methods.dragConfig.call({
            $options: { constants: { DRAG_GROUP: 'experience-studio-sidebar-tree' } },
            allowDragAndDrop: true,
            contentElement: {
                id: 'parent',
                component: 'Plugin:Container',
                slots: {
                    main: [
                        {
                            id: 'child',
                            component: 'Plugin:Container',
                            slots: { content: [{ id: 'grandchild', component: 'content:text' }] },
                        },
                    ],
                    empty: [],
                    aside: [{ id: 'aside', component: 'content:text' }],
                },
            },
            onDropElement: jest.fn(),
        }) as { data: { elementId: string; elementComponent: string; subtreeIds: string[] } };

        expect(dragConfig.data).toEqual({
            elementId: 'parent',
            elementComponent: 'Plugin:Container',
            subtreeIds: [
                'parent',
                'child',
                'grandchild',
                'aside',
            ],
        });
    });

    it('marks dropping into dragged subtree as invalid', () => {
        const vm = {
            allowDragAndDrop: true,
            validateMoveTarget: null,
        };

        expect(
            methods.validateMoveDrop.call(
                vm,
                {
                    elementId: 'parent',
                    subtreeIds: [
                        'parent',
                        'child',
                    ],
                },
                { newParentElementId: 'child', newSlotName: 'main', newIndex: 0 },
            ),
        ).toBe(false);
    });

    it('emits the add-element trigger as the picker anchor', () => {
        const $emit = jest.fn();
        const trigger = document.createElement('button');
        const vm = {
            $emit,
            contentElement: {
                id: 'element-id',
            },
        };

        methods.onAddElement.call(vm, { name: 'content', addBlockedReason: null }, {
            currentTarget: trigger,
        } as unknown as MouseEvent);

        expect($emit).toHaveBeenCalledWith('add-element', {
            parentElementId: 'element-id',
            slotName: 'content',
            anchorElement: trigger,
        });
    });
});
