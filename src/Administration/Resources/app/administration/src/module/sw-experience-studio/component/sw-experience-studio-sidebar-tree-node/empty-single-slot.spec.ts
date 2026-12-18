import { mount, type DOMWrapper } from '@vue/test-utils';
import sidebarTreeNodeComponent, { type SlotAddBlockerResolver } from './index';

const SNIPPETS: Record<string, string> = {
    'slots.content.description': 'Shown inside the element.',
    'sw-experience-studio.detail.sidebarTree.addElementNoTypeAvailable': 'No element type available.',
};

const elementAddButton = '.sw-experience-studio-sidebar-tree-node__element .sw-experience-studio-sidebar-tree-node__add';

describe('module/sw-experience-studio/component/sw-experience-studio-sidebar-tree-node empty single slot', () => {
    let getStore: jest.SpyInstance;
    let wrapper: ReturnType<typeof mountNode> | null = null;
    const dropPayloads = new WeakMap<Element, unknown>();

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        getStore.mockRestore();
    });

    function mountNode(definedSlots: Array<Record<string, unknown>>, getSlotAddBlocker?: SlotAddBlockerResolver) {
        getStore = jest.spyOn(Shopware.Store, 'get').mockReturnValue({
            getByName: (name: string) => (name === 'Sw:Test' ? { label: 'Test', slots: definedSlots } : null),
        } as never);

        // mt-tooltip looks its trigger up in the document once mounted.
        return mount(sidebarTreeNodeComponent, {
            attachTo: document.body,
            props: {
                element: { id: 'parent', component: 'Sw:Test', slots: {} } as never,
                getSlotAddBlocker,
            },
            global: {
                provide: { acl: { can: () => true } },
                mocks: { $t: (key: string) => SNIPPETS[key] ?? key, $te: (key: string) => key in SNIPPETS },
                directives: {
                    draggable: {},
                    droppable: {
                        mounted(element: Element, binding: { value: { data: unknown } }) {
                            dropPayloads.set(element, binding.value.data);
                        },
                    },
                },
                stubs: { 'mt-icon': true, 'sw-experience-studio-sidebar-tree-node': true },
            },
        });
    }

    function tooltipOf(trigger: Pick<DOMWrapper<Element>, 'attributes'>): HTMLElement | null {
        const tooltipId = trigger.attributes('aria-describedby');

        return tooltipId ? (document.getElementById(tooltipId)?.querySelector('.mt-tooltip__content') ?? null) : null;
    }

    const SLOT_ROW = '.sw-experience-studio-sidebar-tree-node__slot-header';
    const SLIM_DROP_ZONE = '.sw-experience-studio-sidebar-tree-node__slot-drop-target';
    const child = { id: 'child', component: 'Sw:Text' };

    function contentSlot(description?: string) {
        return [{ name: 'content', title: 'Content', descriptionSnippet: description }];
    }

    /** @characterization */
    it('shows the row of that slot with its add button and drop target, like a slot among several', async () => {
        wrapper = mountNode(contentSlot('slots.content.description'));
        const slotRow = wrapper.get(SLOT_ROW);
        const addButton = slotRow.get('.sw-experience-studio-sidebar-tree-node__add');

        expect(slotRow.get('.sw-experience-studio-sidebar-tree-node__slot-title').text()).toBe('Content');
        expect(slotRow.get('.sw-experience-studio-sidebar-tree-node__slot-title').classes()).not.toContain('is--filled');
        expect(tooltipOf(addButton)?.textContent).toBe('ContentShown inside the element.');
        expect(dropPayloads.get(slotRow.element)).toEqual({
            newParentElementId: 'parent',
            newSlotName: 'content',
            newIndex: null,
        });
        expect(wrapper.find(SLIM_DROP_ZONE).exists()).toBe(false);
        expect(wrapper.find(elementAddButton).exists()).toBe(false);
        expect(wrapper.get('.sw-experience-studio-sidebar-tree-node__children').classes()).not.toContain('is--single-slot');
        expect(wrapper.find('.sw-experience-studio-sidebar-tree-node__child-count').exists()).toBe(false);

        await addButton.trigger('click');

        expect(wrapper.emitted('add-element')?.[0]?.[0]).toMatchObject({
            parentElementId: 'parent',
            slotName: 'content',
        });
    });

    /** @characterization */
    it('explains why nothing can be added on that slot row', () => {
        wrapper = mountNode(contentSlot(), () => ({ reason: 'no-type-available' }));
        const addButton = wrapper.get(`${SLOT_ROW} .sw-experience-studio-sidebar-tree-node__add`);

        expect(addButton.attributes('aria-disabled')).toBe('true');
        expect(tooltipOf(addButton)?.textContent).toBe('ContentNo element type available.');
    });

    /** @characterization */
    it('hands over to the element row with the first child and takes over again without the last', async () => {
        wrapper = mountNode(contentSlot());

        await wrapper.setProps({ element: { id: 'parent', component: 'Sw:Test', slots: { content: [child] } } });

        expect(wrapper.find(SLOT_ROW).exists()).toBe(false);
        expect(wrapper.find(elementAddButton).exists()).toBe(true);
        expect(wrapper.find(SLIM_DROP_ZONE).exists()).toBe(true);

        await wrapper.setProps({ element: { id: 'parent', component: 'Sw:Test', slots: { content: [] } } });

        expect(wrapper.find(SLOT_ROW).exists()).toBe(true);
        expect(wrapper.find(elementAddButton).exists()).toBe(false);
        expect(wrapper.find(SLIM_DROP_ZONE).exists()).toBe(false);
    });

    /** @characterization */
    it('keeps its toggle and collapses to a row without a child count', async () => {
        wrapper = mountNode(contentSlot());

        await wrapper.get('.sw-experience-studio-sidebar-tree-node__toggle').trigger('click');

        expect(wrapper.find('.sw-experience-studio-sidebar-tree-node__children').exists()).toBe(false);
        expect(wrapper.find('.sw-experience-studio-sidebar-tree-node__child-count').exists()).toBe(false);
    });

    /** @characterization */
    it('offers the add button of the hidden slot row on the collapsed element row', async () => {
        wrapper = mountNode(contentSlot('slots.content.description'));
        const toggle = wrapper.get('.sw-experience-studio-sidebar-tree-node__toggle');

        await toggle.trigger('click');
        const addButton = wrapper.get(elementAddButton);

        expect(tooltipOf(addButton)?.textContent).toBe('Shown inside the element.');

        await addButton.trigger('click');

        expect(wrapper.emitted('add-element')?.[0]?.[0]).toMatchObject({
            parentElementId: 'parent',
            slotName: 'content',
        });

        await toggle.trigger('click');

        expect(wrapper.find(elementAddButton).exists()).toBe(false);
    });

    /** @characterization */
    it('offers no add button on the collapsed row of an element with several empty slots', async () => {
        wrapper = mountNode([{ name: 'content' }, { name: 'aside' }]);

        await wrapper.get('.sw-experience-studio-sidebar-tree-node__toggle').trigger('click');

        expect(wrapper.find(elementAddButton).exists()).toBe(false);
    });
});
