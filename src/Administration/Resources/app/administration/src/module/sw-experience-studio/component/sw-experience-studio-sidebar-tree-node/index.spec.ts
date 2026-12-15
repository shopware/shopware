import { mount } from '@vue/test-utils';
import sidebarTreeNodeComponent from './index';
import { getContentElementLabel } from '../../util/content-element-label.util';

jest.mock('../../util/content-element-label.util', () => ({
    getContentElementLabel: jest.fn(),
}));

const SYSTEM_LANGUAGE_ID = '2fbb5fe2e29a4d70aa5854ce7ce3e20b';

describe('module/sw-experience-studio/component/sw-experience-studio-sidebar-tree-node', () => {
    const computed = (sidebarTreeNodeComponent as unknown as { computed: Record<string, (...args: unknown[]) => unknown> })
        .computed;
    const methods = (sidebarTreeNodeComponent as unknown as { methods: Record<string, (...args: unknown[]) => unknown> })
        .methods;

    const labelMock = getContentElementLabel as jest.Mock;

    beforeEach(() => {
        labelMock.mockReset();
    });

    it('labels the node using its selected language and the Administration type-label fallback', () => {
        labelMock.mockReturnValue('Headline');
        const contentElement = {
            id: 'element-1',
            component: 'Sw:Content:Text',
        };
        const declaredProperties = {
            title: { translatable: true },
        };
        const elementTypeStore = {
            getByName: (name: string) =>
                name === 'Sw:Content:Text'
                    ? { properties: declaredProperties, label: 'Text', labelSnippet: 'element.text' }
                    : null,
        };

        expect(
            computed.label.call({
                contentElement,
                elementTypeStore,
                languageId: 'german',
                typeLabel: 'Fließtext',
            }),
        ).toBe('Headline');
        expect(labelMock).toHaveBeenCalledWith(contentElement, declaredProperties, 'german', 'Fließtext');
    });

    it('labels the node without declared properties and type label when its type is not in the store', () => {
        const contentElement = {
            id: 'element-1',
            component: 'Sw:Content:Unknown',
        };

        computed.label.call({
            contentElement,
            elementTypeStore: { getByName: () => null },
            languageId: SYSTEM_LANGUAGE_ID,
            typeLabel: undefined,
        });

        expect(labelMock).toHaveBeenCalledWith(contentElement, undefined, SYSTEM_LANGUAGE_ID, undefined);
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

    /** @characterization */
    it('marks an element whose type is not registered once the types are loaded', () => {
        const contentElement = { component: 'Cms:AcmeTeaser' };

        expect(
            computed.isUnknownType.call({ contentElement, elementTypeStore: { hasLoaded: true, getByName: () => null } }),
        ).toBe(true);
        expect(
            computed.isUnknownType.call({ contentElement, elementTypeStore: { hasLoaded: false, getByName: () => null } }),
        ).toBe(false);
        expect(
            computed.isUnknownType.call({
                contentElement,
                elementTypeStore: { hasLoaded: true, getByName: () => ({ icon: null }) },
            }),
        ).toBe(false);
    });

    /** @characterization */
    it('shows an element of an unknown type with a warning icon and tells to replace it', () => {
        const $t = jest.fn((key: string, values: Record<string, string>) => `${key}:${values.component}`);

        expect(computed.typeIcon.call({ isUnknownType: true, contentElement: { component: 'Cms:AcmeTeaser' } })).toBe(
            'regular-exclamation-triangle',
        );
        expect(computed.labelTitle.call({ isUnknownType: true, contentElement: { component: 'Cms:AcmeTeaser' }, $t })).toBe(
            'sw-experience-studio.detail.sidebarTree.unknownElementType:Cms:AcmeTeaser',
        );
        expect(computed.labelTitle.call({ isUnknownType: false, typeLabel: 'Text', $t })).toBe('Text');
    });

    /** @characterization */
    it('offers no duplicate action for an element of an unknown type', () => {
        const getStore = jest.spyOn(Shopware.Store, 'get').mockReturnValue({
            hasLoaded: true,
            getByName: () => null,
        } as never);
        const wrapper = mount(sidebarTreeNodeComponent, {
            props: {
                element: { id: 'unknown', component: 'acme-teaser' } as never,
            },
            global: {
                provide: { acl: { can: () => true } },
                directives: { draggable: {}, droppable: {} },
                stubs: { 'mt-icon': true },
            },
        });

        try {
            const actions = wrapper.findAll('.sw-experience-studio-sidebar-tree-node__action');

            expect(actions).toHaveLength(1);
            expect(actions[0].attributes('aria-label')).toBe('sw-experience-studio.detail.sidebarTree.deleteElement');
        } finally {
            wrapper.unmount();
            getStore.mockRestore();
        }
    });

    /** @characterization */
    it('does not duplicate an element of an unknown type', () => {
        const $emit = jest.fn();

        methods.onDuplicateElement.call({ isUnknownType: true, contentElement: { id: 'unknown' }, $emit });
        methods.onDuplicateElement.call({ isUnknownType: false, contentElement: { id: 'known' }, $emit });

        expect($emit).toHaveBeenCalledTimes(1);
        expect($emit).toHaveBeenCalledWith('duplicate-element', 'known');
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
        };

        expect(computed.slotEntries.call(vm)).toEqual([
            {
                name: 'content',
                elements: [],
            },
        ]);
    });

    it('emits move payload when dropping an element into a slot', () => {
        const $emit = jest.fn();
        const vm = {
            $emit,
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
            collectSubtreeIds: methods.collectSubtreeIds,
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

        methods.onAddElement.call(vm, 'content', { currentTarget: trigger } as unknown as MouseEvent);

        expect($emit).toHaveBeenCalledWith('add-element', {
            parentElementId: 'element-id',
            slotName: 'content',
            anchorElement: trigger,
        });
    });
});
