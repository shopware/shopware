import { mount, type VueWrapper } from '@vue/test-utils';
import { reactive } from 'vue';
import type { ContentElementNode } from 'src/core/service/content-element.types';
import sidebarTreeNodeComponent from './index';

type ElementType = {
    label: string;
    slots: Array<{ name: string }>;
    properties?: Record<string, Record<string, unknown>>;
    previewProperty?: string;
};

const ELEMENT_TYPES: Record<string, ElementType> = {
    'Sw:Section': { label: 'Section', slots: [{ name: 'header' }, { name: 'main' }] },
    'Sw:Box': { label: 'Box', slots: [{ name: 'content' }] },
    'Sw:Text': { label: 'Text', slots: [] },
    'Sw:RichText': {
        label: 'Rich text',
        slots: [],
        properties: { text: { type: 'string', translatable: true, adminUI: { component: 'text-editor' } } },
        previewProperty: 'text',
    },
    'Sw:Tab': {
        label: 'Tab',
        slots: [{ name: 'content' }],
        properties: { title: { type: 'string', translatable: false, adminUI: { component: 'text' } } },
        previewProperty: 'title',
    },
};

const NODE_NAME = 'sw-experience-studio-sidebar-tree-node';
const NODE = '.sw-experience-studio-sidebar-tree-node';
const ROW = '.sw-experience-studio-sidebar-tree-node__element';
const LABEL = '.sw-experience-studio-sidebar-tree-node__label';
const ACTIONS = '.sw-experience-studio-sidebar-tree-node__actions';
const ADD = '.sw-experience-studio-sidebar-tree-node__add';
const CHILDREN = '.sw-experience-studio-sidebar-tree-node__children';
const CHILD_COUNT = '.sw-experience-studio-sidebar-tree-node__child-count';
const TOGGLE = '.sw-experience-studio-sidebar-tree-node__toggle';
const SLOT_ROW = '.sw-experience-studio-sidebar-tree-node__slot-header';
const SLIM_DROP_ZONE = '.sw-experience-studio-sidebar-tree-node__slot-drop-target';
const SELECTION_PARENT = 'is--selection-parent';

function $t(key: string, params?: Record<string, unknown>, plural?: number): string {
    if (key === 'sw-experience-studio.detail.sidebarTree.childElementCount') {
        return plural === 1 ? '1 element' : `${String(params?.count)} elements`;
    }

    if (key === 'sw-experience-studio.detail.sidebarTree.addElementToSlot') {
        return `Add element to ${String(params?.slot)}`;
    }

    return key;
}

function element(
    id: string,
    component: string,
    slots?: Record<string, ContentElementNode[]>,
    name?: string,
): ContentElementNode {
    return { id, component, slots, properties: name === undefined ? {} : { name } } as ContentElementNode;
}

/**
 * outer (box, root)
 *   middle (box)
 *     inner (section)
 *       header: [intro "Welcome"]
 *       main: [plain]
 */
function nestedBoxes(): ContentElementNode {
    return element('outer', 'Sw:Box', {
        content: [
            element('middle', 'Sw:Box', {
                content: [
                    element('inner', 'Sw:Section', {
                        header: [element('intro', 'Sw:Text', undefined, 'Welcome')],
                        main: [element('plain', 'Sw:Text')],
                    }),
                ],
            }),
        ],
    });
}

describe('module/sw-experience-studio/component/sw-experience-studio-sidebar-tree-node orientation', () => {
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
            props: {
                element: rootElement,
                selectedElementId: selectedElementId ?? undefined,
            },
            global: {
                provide: { acl: { can: () => true } },
                mocks: { $t, $te: () => false },
                stubs: { 'mt-icon': true },
            },
        }) as unknown as VueWrapper;
    }

    /** The mounted root node and every nested node; `findAllComponents` alone leaves out the root. */
    function renderedNodes(): VueWrapper[] {
        if (!wrapper) {
            throw new Error('Nothing is mounted');
        }

        return [wrapper, ...(wrapper.findAllComponents({ name: NODE_NAME }) as unknown as VueWrapper[])];
    }

    function idOf(node: VueWrapper): string {
        return (node.props() as { element: ContentElementNode }).element.id;
    }

    function nodeOf(elementId: string): VueWrapper {
        const node = renderedNodes().find((candidate) => idOf(candidate) === elementId);

        if (!node) {
            throw new Error(`No tree node renders ${elementId}`);
        }

        return node;
    }

    /** The node's own root element; its nested nodes live further down in it. */
    function rootElementOf(elementId: string): Element {
        return nodeOf(elementId).get(NODE).element;
    }

    function ownPartOf(elementId: string, selector: string): Element | null {
        return Array.from(rootElementOf(elementId).children).find((child) => child.matches(selector)) ?? null;
    }

    function ownChildrenOf(elementId: string): Element | null {
        return ownPartOf(elementId, CHILDREN);
    }

    function isRendered(elementId: string): boolean {
        return renderedNodes().some((candidate) => idOf(candidate) === elementId);
    }

    function isExpanded(elementId: string): boolean {
        return ownChildrenOf(elementId) !== null;
    }

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23932
     * @seeException Decided in this pull request: the fully expanded tree was hard to read in real layouts,
     * so it opens two levels and the path to the selection, marks the parent of the selection
     * and shows how many children a collapsed element holds.
     */
    describe('levels open by default', () => {
        /** @behavior */
        it('opens the root element and collapses every deeper element that has slots', () => {
            wrapper = mountNode(nestedBoxes());

            expect(isExpanded('outer')).toBe(true);
            expect(isExpanded('middle')).toBe(false);
            expect(isRendered('inner')).toBe(false);
        });

        /** @characterization */
        it('keeps the child count on an element collapsed for its depth', () => {
            wrapper = mountNode(nestedBoxes());

            expect(ownPartOf('outer', ROW)?.querySelector(CHILD_COUNT)).toBeNull();
            expect(nodeOf('middle').get(CHILD_COUNT).text()).toBe('1');
        });

        /** @characterization */
        it('opens a deeper element on a manual toggle and leaves the level below it collapsed', async () => {
            wrapper = mountNode(nestedBoxes());

            await nodeOf('middle').get(TOGGLE).trigger('click');

            expect(isExpanded('middle')).toBe(true);
            expect(isExpanded('inner')).toBe(false);
            expect(nodeOf('inner').get(CHILD_COUNT).text()).toBe('2');
        });

        /** @behavior */
        it('opens the selected element and all its ancestors, however deep', async () => {
            wrapper = mountNode(nestedBoxes());

            await wrapper.setProps({ selectedElementId: 'inner' });

            expect(isExpanded('middle')).toBe(true);
            expect(isExpanded('inner')).toBe(true);
        });

        /** @characterization */
        it('leaves a deeper element collapsed on the add click, so a cancelled picker changes nothing', async () => {
            wrapper = mountNode(nestedBoxes());

            await nodeOf('middle').get(`${ROW} ${ADD}`).trigger('click');

            expect(isExpanded('middle')).toBe(false);
            expect(wrapper.emitted('add-element')?.[0]).toEqual([
                expect.objectContaining({ parentElementId: 'middle', slotName: 'content' }),
            ]);
        });

        /** @characterization */
        it('opens a deeper element once the page selects the element added into it', async () => {
            wrapper = mountNode(nestedBoxes());
            const withAddedElement = nestedBoxes();
            withAddedElement.slots?.content[0].slots?.content.push(element('added', 'Sw:Text'));

            await nodeOf('middle').get(`${ROW} ${ADD}`).trigger('click');
            await wrapper.setProps({ element: withAddedElement, selectedElementId: 'added' });

            expect(isExpanded('middle')).toBe(true);
            expect(isRendered('added')).toBe(true);
        });

        /** @characterization */
        it('collapses a deeper element without stored slots once its late type reveals slots', async () => {
            delete loadedTypes['Sw:Section'];
            wrapper = mountNode(element('outer', 'Sw:Box', { content: [element('late', 'Sw:Section')] }));

            expect(nodeOf('late').find(TOGGLE).exists()).toBe(false);

            loadedTypes['Sw:Section'] = ELEMENT_TYPES['Sw:Section'];
            await flushPromises();

            expect(nodeOf('late').get(TOGGLE).attributes('aria-expanded')).toBe('false');
            expect(isExpanded('late')).toBe(false);
            expect(isExpanded('outer')).toBe(true);
        });
    });

    describe('icons', () => {
        function iconsIn(container: Element | null): Array<[string | null, string | null]> {
            return Array.from(container?.querySelectorAll('mt-icon-stub') ?? []).map((icon) => [
                icon.getAttribute('name'),
                icon.getAttribute('size'),
            ]);
        }

        /** @characterization */
        it('draws the glyphs of an element row smaller than their boxes', async () => {
            wrapper = mountNode(nestedBoxes());

            expect(iconsIn(ownPartOf('outer', ROW))).toEqual([
                ['regular-chevron-down-xs', '8px'],
                ['bars-square-s', '14px'],
                ['regular-ban', '16px'],
                ['regular-duplicate', '14px'],
                ['regular-trash', '14px'],
                ['regular-plus-xs', '10px'],
            ]);

            await nodeOf('outer').get(TOGGLE).trigger('click');

            expect(iconsIn(ownPartOf('outer', ROW))[0]).toEqual(['regular-chevron-right-xs', '8px']);
        });

        /** @characterization */
        it('centres the type icon in a box of its own', () => {
            wrapper = mountNode(element('text', 'Sw:Text'));
            const box = wrapper.get(`${LABEL} > .sw-experience-studio-sidebar-tree-node__type-icon-box`);

            expect(box.element).toBe(wrapper.get(LABEL).element.firstElementChild);
            expect(iconsIn(box.element)).toEqual([['bars-square-s', '14px']]);
        });

        /** @characterization */
        it('draws the add glyph of a slot row like the one of an element row', () => {
            wrapper = mountNode(element('section', 'Sw:Section'));

            expect(iconsIn(wrapper.get(`${SLOT_ROW} > ${ADD}`).element)).toEqual([['regular-plus-xs', '10px']]);
        });
    });

    describe('slim drop zones', () => {
        // Where containers end at the same height, their zones overlap and the innermost one must win.
        /** @characterization */
        it('stacks the zone of a nested container above the one of its parent', async () => {
            wrapper = mountNode(nestedBoxes());
            await nodeOf('middle').get(TOGGLE).trigger('click');
            const zIndexOf = (elementId: string) => {
                const slot = ownChildrenOf(elementId)?.firstElementChild;
                const zone = Array.from(slot?.children ?? []).find((child) => child.matches(SLIM_DROP_ZONE));

                return (zone as HTMLElement).style.zIndex;
            };

            expect([zIndexOf('outer'), zIndexOf('middle')]).toEqual(['1', '2']);
        });
    });

    describe('root level', () => {
        /** @characterization */
        it('marks only the root element', async () => {
            wrapper = mountNode(nestedBoxes());
            await nodeOf('middle').get(TOGGLE).trigger('click');

            expect(rootElementOf('outer').classList).toContain('is--root');
            expect(rootElementOf('middle').classList).not.toContain('is--root');
            expect(rootElementOf('inner').classList).not.toContain('is--root');
        });
    });

    describe('add button', () => {
        /** @characterization */
        it('keeps the add button of an element row visible at its end, right of duplicate and delete', () => {
            wrapper = mountNode(nestedBoxes());
            const row = nodeOf('outer').get(ROW);
            const actions = row.get(`:scope > ${ACTIONS}`);

            expect(Array.from(actions.element.children).map((button) => button.getAttribute('aria-label'))).toEqual([
                'sw-experience-studio.detail.sidebarTree.duplicateElement',
                'sw-experience-studio.detail.sidebarTree.deleteElement',
            ]);
            expect(row.element.lastElementChild?.matches(ADD)).toBe(true);
            expect(row.element.lastElementChild?.getAttribute('aria-label')).toBe('Add element to Box');
            expect(actions.element.nextElementSibling).toBe(row.element.lastElementChild);
            expect(wrapper.findAll(`${ACTIONS} ${ADD}`)).toHaveLength(0);
        });

        /** @characterization */
        it('labels the add button with an author-written name as plain attribute text', () => {
            const title = 'Sizes <M & >L "new" <img src=x onerror=alert(1)>';
            wrapper = mountNode({
                id: 'tab',
                component: 'Sw:Tab',
                properties: { title },
                slots: { content: [element('text', 'Sw:Text')] },
            } as unknown as ContentElementNode);
            const addButton = wrapper.get(`${ROW} ${ADD}`);

            expect(addButton.attributes('aria-label')).toBe(`Add element to ${title}`);
            expect(wrapper.find(`${ROW} img`).exists()).toBe(false);
        });

        /** @characterization */
        it('keeps the add button of a slot row outside the revealed actions', () => {
            wrapper = mountNode(element('section', 'Sw:Section'));

            expect(wrapper.findAll(`${SLOT_ROW} > ${ADD}`)).toHaveLength(2);
            expect(wrapper.findAll(`${ACTIONS} ${ADD}`)).toHaveLength(0);
        });
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23932
     * @seeException Decided in this pull request: the fully expanded tree was hard to read in real layouts,
     * so it opens two levels and the path to the selection, marks the parent of the selection
     * and shows how many children a collapsed element holds.
     */
    describe('context of the selection', () => {
        function selectionParents(): string[] {
            return renderedNodes()
                .map(idOf)
                .filter((elementId) => ownChildrenOf(elementId)?.classList.contains(SELECTION_PARENT));
        }

        /** @behavior */
        it('marks the guide line of the direct parent only', () => {
            wrapper = mountNode(nestedBoxes(), 'plain');

            expect(selectionParents()).toEqual(['inner']);
        });

        /** @behavior */
        it('follows the selection and marks nothing for a root element or without a selection', async () => {
            wrapper = mountNode(nestedBoxes(), 'middle');

            expect(selectionParents()).toEqual(['outer']);

            await wrapper.setProps({ selectedElementId: 'outer' });

            expect(selectionParents()).toEqual([]);

            await wrapper.setProps({ selectedElementId: null });

            expect(selectionParents()).toEqual([]);
        });
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23932
     * @seeException Decided in this pull request: type names and technical slot names did not tell the rows apart,
     * so slots show a translatable title, elements their own content, and the type moves to the icon.
     */
    describe('type tooltip', () => {
        const TYPE_ICON = '.sw-experience-studio-sidebar-tree-node__type-icon-box';
        const NAME = '.sw-experience-studio-sidebar-tree-node__name';

        function tooltipOf(trigger: Element): string | null {
            const tooltipId = trigger.getAttribute('aria-describedby');

            return tooltipId
                ? (document.getElementById(tooltipId)?.querySelector('.mt-tooltip__content')?.textContent ?? null)
                : null;
        }

        /** @behavior */
        it('names the type on the type icon of every row, whatever the row reads', () => {
            wrapper = mountNode(nestedBoxes(), 'plain');

            expect(nodeOf('intro').get(LABEL).text()).toBe('Welcome');
            expect(tooltipOf(nodeOf('intro').get(TYPE_ICON).element)).toBe('Text');
            expect(nodeOf('plain').get(LABEL).text()).toBe('Text');
            expect(tooltipOf(nodeOf('plain').get(TYPE_ICON).element)).toBe('Text');
            expect(wrapper.find('[title]').exists()).toBe(false);
        });

        /** @behavior */
        it('shows the content of a text element as its name and the type on its icon', async () => {
            const richText = {
                id: 'rich',
                component: 'Sw:RichText',
                properties: {
                    text: { [Shopware.Context.api.systemLanguageId as string]: '<p>Welcome to the <b>winter</b> sale</p>' },
                },
            } as unknown as ContentElementNode;
            wrapper = mountNode(element('box', 'Sw:Box', { content: [richText] }));
            await wrapper.setProps({ languageIdChain: [Shopware.Context.api.systemLanguageId] });

            expect(nodeOf('rich').get(LABEL).text()).toBe('Welcome to the winter sale');
            expect(tooltipOf(nodeOf('rich').get(TYPE_ICON).element)).toBe('Rich text');
        });

        /** @characterization */
        it('renders markup that survives as text of the name, never as elements', () => {
            const payload = '&lt;img src=x onerror=alert(1)&gt;';
            wrapper = mountNode({
                id: 'rich',
                component: 'Sw:RichText',
                properties: { text: { [Shopware.Context.api.systemLanguageId as string]: payload } },
            } as unknown as ContentElementNode);

            expect(wrapper.get(LABEL).text()).toBe('<img src=x onerror=alert(1)>');
            expect(wrapper.find(`${ROW} img`).exists()).toBe(false);
        });

        /** @characterization */
        it('keeps the type on the icon while the truncated name shows in a tooltip of its own', async () => {
            wrapper = mountNode({
                id: 'rich',
                component: 'Sw:RichText',
                properties: { text: { [Shopware.Context.api.systemLanguageId as string]: '<p>Winter sale</p>' } },
            } as unknown as ContentElementNode);

            expect(tooltipOf(wrapper.get(NAME).element)).toBeNull();

            Object.defineProperty(wrapper.get(NAME).element, 'scrollWidth', { value: 200 });
            await wrapper.get(NAME).trigger('pointerenter');

            expect(tooltipOf(wrapper.get(NAME).element)).toBe('Winter sale');
            expect(tooltipOf(wrapper.get(TYPE_ICON).element)).toBe('Rich text');
        });

        /** @characterization */
        it('shows no type tooltip for an element whose type is unknown', () => {
            wrapper = mountNode(element('unknown', 'Sw:Missing'));

            expect(wrapper.get(TYPE_ICON).attributes('aria-describedby')).toBeUndefined();
            expect(wrapper.find('[title]').exists()).toBe(false);
        });
    });
});
