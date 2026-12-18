import { mount, type VueWrapper } from '@vue/test-utils';
import { reactive } from 'vue';
import type { ContentElementNode } from 'src/core/service/content-element.types';
import sidebarTreeNodeComponent from './index';

function slotsNamed(...names: string[]): Array<{ name: string }> {
    return names.map((name) => ({ name }));
}

type ElementType = { label: string; slots: Array<{ name: string }> };

const ELEMENT_TYPES: Record<string, ElementType> = {
    'Sw:Four': { label: 'Four', slots: slotsNamed('a', 'b', 'c', 'd') },
    'Sw:Five': { label: 'Five', slots: slotsNamed('a', 'b', 'c', 'd', 'e') },
    'Sw:Box': { label: 'Box', slots: slotsNamed('content') },
    'Sw:Text': { label: 'Text', slots: [] },
};

const NODE_NAME = 'sw-experience-studio-sidebar-tree-node';
const CHILDREN = '.sw-experience-studio-sidebar-tree-node__children';
const CHILD_COUNT = '.sw-experience-studio-sidebar-tree-node__child-count';
const TOGGLE = '.sw-experience-studio-sidebar-tree-node__toggle';
const ADD_ON_ELEMENT_ROW = '.sw-experience-studio-sidebar-tree-node__element .sw-experience-studio-sidebar-tree-node__add';

function $t(key: string, params?: Record<string, unknown>, plural?: number): string {
    if (key === 'sw-experience-studio.detail.sidebarTree.childElementCount') {
        return plural === 1 ? '1 element' : `${String(params?.count)} elements`;
    }

    return key;
}

function element(id: string, component: string, slots?: Record<string, ContentElementNode[]>): ContentElementNode {
    return { id, component, slots } as ContentElementNode;
}

function texts(...ids: string[]): ContentElementNode[] {
    return ids.map((id) => element(id, 'Sw:Text'));
}

/**
 * @behavior
 * @see https://github.com/shopware/shopware/pull/23932
 * @seeException Decided in this pull request: the fully expanded tree was hard to read in real layouts,
 * so it opens two levels and the path to the selection, marks the parent of the selection
 * and shows how many children a collapsed element holds.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-sidebar-tree-node collapse', () => {
    let getStore: jest.SpyInstance;
    let wrapper: VueWrapper | null = null;
    let loadedTypes: Record<string, ElementType>;

    beforeEach(() => {
        loadedTypes = reactive({ ...ELEMENT_TYPES });
        getStore = jest.spyOn(Shopware.Store, 'get').mockReturnValue({
            getByName: (name: string) => loadedTypes[name] ?? null,
        } as never);
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        getStore.mockRestore();
    });

    function mountNode(rootElement: ContentElementNode, selectedElementId: string | null = null): VueWrapper {
        // mt-tooltip looks its trigger up in the document once mounted.
        return mount(sidebarTreeNodeComponent, {
            attachTo: document.body,
            props: { element: rootElement, selectedElementId: selectedElementId ?? undefined },
            global: {
                provide: { acl: { can: () => true } },
                mocks: { $t, $te: () => false },
                stubs: { 'mt-icon': true },
            },
        }) as unknown as VueWrapper;
    }

    function isExpanded(node: VueWrapper): boolean {
        return node.find(CHILDREN).exists();
    }

    function nodeOf(elementId: string): VueWrapper {
        if (!wrapper) {
            throw new Error('Nothing is mounted');
        }

        const node = wrapper
            .findAllComponents({ name: NODE_NAME })
            .find((candidate) => (candidate.props('element') as ContentElementNode).id === elementId);

        if (!node) {
            throw new Error(`No tree node renders ${elementId}`);
        }

        return node as VueWrapper;
    }

    describe('initial state', () => {
        /** @characterization */
        it.each([
            ['four defined slots', element('root', 'Sw:Four'), true],
            ['five defined slots', element('root', 'Sw:Five'), false],
            [
                'four defined slots and one stored slot the type does not define',
                element('root', 'Sw:Four', { legacy: [] }),
                false,
            ],
            ['one slot', element('root', 'Sw:Box'), true],
        ])('starts an element with %s expanded: %s', (_label, rootElement, expanded) => {
            wrapper = mountNode(rootElement);

            expect(isExpanded(wrapper)).toBe(expanded);
        });

        /** @behavior */
        it('starts an element open when the selection lies inside it', () => {
            wrapper = mountNode(element('root', 'Sw:Five', { a: texts('selected') }), 'selected');

            expect(isExpanded(wrapper)).toBe(true);
        });
    });

    describe('child count', () => {
        /** @behavior */
        it.each([
            ['nothing without children', {}, null],
            ['the count of one child', { a: texts('one') }, '1'],
            ['the direct children across all slots', { a: texts('one', 'two'), e: texts('three') }, '3'],
        ])('shows %s on a collapsed element row', (_label, slots, expected) => {
            wrapper = mountNode(element('root', 'Sw:Five', slots));

            expect(wrapper.find(CHILD_COUNT).exists() ? wrapper.get(CHILD_COUNT).text() : null).toBe(expected);
        });

        /** @characterization */
        it('counts only direct children, not nested ones', () => {
            wrapper = mountNode(element('root', 'Sw:Five', { a: [element('box', 'Sw:Box', { content: texts('nested') })] }));

            expect(wrapper.get(CHILD_COUNT).text()).toBe('1');
            expect(wrapper.get(CHILD_COUNT).attributes('aria-label')).toBe('1 element');
        });

        /** @characterization */
        it.each([
            ['without an add button', element('root', 'Sw:Five', { a: texts('one') }), true],
            [
                'next to an add button',
                element('root', 'Sw:Box', { content: texts('one', 'two', 'three', 'four', 'five') }),
                false,
            ],
        ])('places the count in the add button column only %s', async (_label, rootElement, inAddColumn) => {
            wrapper = mountNode(rootElement);

            if (isExpanded(wrapper)) {
                await wrapper.get(TOGGLE).trigger('click');
            }

            expect(wrapper.find(ADD_ON_ELEMENT_ROW).exists()).toBe(!inAddColumn);
            expect(wrapper.get(CHILD_COUNT).classes('is--in-add-column')).toBe(inAddColumn);
        });

        /** @behavior */
        it('shows the count on any collapsed element and hides it while expanded', async () => {
            wrapper = mountNode(element('root', 'Sw:Box', { content: texts('one', 'two') }));

            expect(wrapper.find(CHILD_COUNT).exists()).toBe(false);

            await wrapper.get(TOGGLE).trigger('click');

            expect(wrapper.get(CHILD_COUNT).text()).toBe('2');
            expect(wrapper.get(CHILD_COUNT).attributes('aria-label')).toBe('2 elements');

            const tooltipId = wrapper.get(CHILD_COUNT).attributes('aria-describedby');

            expect(document.getElementById(tooltipId ?? '')?.querySelector('.mt-tooltip__content')?.textContent).toBe(
                '2 elements',
            );
        });
    });

    describe('element types arriving after the layout', () => {
        // Before its type is known, the element lists only its one stored slot.
        function mountBeforeTypesLoad(selectedElementId: string | null = null): VueWrapper {
            delete loadedTypes['Sw:Five'];

            return mountNode(element('root', 'Sw:Five', { a: texts('one') }), selectedElementId);
        }

        /** @characterization */
        it('collapses an element once its type reveals more than four slots', async () => {
            wrapper = mountBeforeTypesLoad();

            expect(isExpanded(wrapper)).toBe(true);

            loadedTypes['Sw:Five'] = ELEMENT_TYPES['Sw:Five'];
            await flushPromises();

            expect(isExpanded(wrapper)).toBe(false);
        });

        /** @characterization */
        it('keeps an element the user toggled before the types arrived', async () => {
            wrapper = mountBeforeTypesLoad();

            await wrapper.get(TOGGLE).trigger('click');
            await wrapper.get(TOGGLE).trigger('click');
            loadedTypes['Sw:Five'] = ELEMENT_TYPES['Sw:Five'];
            await flushPromises();

            expect(isExpanded(wrapper)).toBe(true);
        });

        /** @characterization */
        it('keeps an element open that a selection opened before the types arrived', async () => {
            wrapper = mountBeforeTypesLoad('one');
            loadedTypes['Sw:Five'] = ELEMENT_TYPES['Sw:Five'];
            await flushPromises();

            expect(isExpanded(wrapper)).toBe(true);
        });
    });

    /** @characterization */
    it('tells assistive technology whether the element is expanded', async () => {
        wrapper = mountNode(element('root', 'Sw:Box'));

        expect(wrapper.get(TOGGLE).attributes('aria-expanded')).toBe('true');

        await wrapper.get(TOGGLE).trigger('click');

        expect(wrapper.get(TOGGLE).attributes('aria-expanded')).toBe('false');
    });

    describe('selection', () => {
        // root (five slots) > nested (five slots) > deep, sibling
        function nestedLayout(): ContentElementNode {
            return element('root', 'Sw:Five', {
                a: [element('nested', 'Sw:Five', { b: texts('deep') })],
                e: texts('sibling'),
            });
        }

        /** @behavior */
        it('expands the ancestors of a selected nested element', async () => {
            wrapper = mountNode(nestedLayout());

            expect(isExpanded(wrapper)).toBe(false);

            await wrapper.setProps({ selectedElementId: 'deep' });

            expect(isExpanded(wrapper)).toBe(true);
            expect(isExpanded(nodeOf('nested'))).toBe(true);
            expect(nodeOf('deep').exists()).toBe(true);
        });

        /** @behavior */
        it('expands the selected element itself', async () => {
            wrapper = mountNode(nestedLayout());

            await wrapper.setProps({ selectedElementId: 'root' });

            expect(isExpanded(wrapper)).toBe(true);
            expect(isExpanded(nodeOf('nested'))).toBe(false);
        });

        /** @characterization */
        it('keeps a manual collapse until a later selection needs the element open', async () => {
            wrapper = mountNode(nestedLayout(), 'deep');

            await wrapper.get(TOGGLE).trigger('click');

            expect(isExpanded(wrapper)).toBe(false);

            await wrapper.setProps({ selectedElementId: null });
            await wrapper.setProps({ selectedElementId: 'unrelated' });

            expect(isExpanded(wrapper)).toBe(false);

            await wrapper.setProps({ selectedElementId: 'sibling' });

            expect(isExpanded(wrapper)).toBe(true);
        });

        /** @characterization */
        it('keeps a manual expand when the selection moves elsewhere', async () => {
            wrapper = mountNode(nestedLayout());

            await wrapper.get(TOGGLE).trigger('click');
            await wrapper.setProps({ selectedElementId: 'unrelated' });

            expect(isExpanded(wrapper)).toBe(true);
        });
    });

    /** @characterization */
    it('keeps a collapsed element collapsed when adding from its row, until the added element is selected', async () => {
        wrapper = mountNode(element('root', 'Sw:Box', { content: texts('one') }));

        await wrapper.get(TOGGLE).trigger('click');
        await wrapper.get(ADD_ON_ELEMENT_ROW).trigger('click');

        expect(isExpanded(wrapper)).toBe(false);
        expect(wrapper.emitted('add-element')).toHaveLength(1);

        await wrapper.setProps({
            element: element('root', 'Sw:Box', { content: texts('one', 'added') }),
            selectedElementId: 'added',
        });

        expect(isExpanded(wrapper)).toBe(true);
    });
});
