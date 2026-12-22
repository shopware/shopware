import { mount } from '@vue/test-utils';
import type { ContentElementNode } from 'src/core/service/content-element.types';
import { resetCurrentDrag } from 'src/app/directive/dragdrop.directive';
import sidebarTreeNodeComponent from '../sw-experience-studio-sidebar-tree-node';
import detailComponent from '../../page/sw-experience-studio-detail';
import sidebarTreeComponent from './index';

const pageMethods = (detailComponent as unknown as { methods: Record<string, (...args: unknown[]) => unknown> }).methods;

const DRAG_START_DELAY_MS = 250;
const ROW = '.sw-experience-studio-sidebar-tree-node__element';
const NODE = '.sw-experience-studio-sidebar-tree-node';
const ROOT_DIVIDER = '.sw-experience-studio-sidebar-tree__root-divider';
const ROOT_DROP_ZONE = '.sw-experience-studio-sidebar-tree__root-drop-zone';
const BLOCKED_ICON = '.sw-experience-studio-sidebar-tree__drop-blocked-icon';

function element(id: string, component: string): ContentElementNode {
    return { id, component } as ContentElementNode;
}

/**
 * @behavior
 * @see https://github.com/shopware/shopware/pull/23932
 * @seeException Decided in this pull request: the rows alone offer no target after the last root element,
 * so the free area below them moves an element to the end of the layout.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-sidebar-tree root drop zone', () => {
    let getStore: jest.SpyInstance;
    let wrapper: ReturnType<typeof mountTree> | null = null;

    beforeEach(() => {
        jest.useFakeTimers();
        getStore = jest.spyOn(Shopware.Store, 'get').mockReturnValue({
            getByName: () => ({ label: 'Text', slots: [] }),
        } as never);
    });

    afterEach(() => {
        document.dispatchEvent(new MouseEvent('mouseup'));
        wrapper?.unmount();
        wrapper = null;
        resetCurrentDrag();
        getStore.mockRestore();
        jest.useRealTimers();
    });

    function mountTree(elementIds: string[] = ['first', 'second'], validateMoveTarget = () => true) {
        // Real draggable and droppable directives; mt-tooltip looks its trigger up in the document.
        const layout = { name: 'Layout', layout: elementIds.map((id) => element(id, 'Sw:Text')) };

        return mount(sidebarTreeComponent, {
            attachTo: document.body,
            props: {
                layout: layout as never,
                validateMoveTarget,
                // The page's own rule for a move that changes nothing.
                isMoveWithoutEffect: (payload: unknown) =>
                    pageMethods.isMoveWithoutEffect.call(
                        { layout, resolveMoveTargetElements: pageMethods.resolveMoveTargetElements },
                        payload,
                    ) as boolean,
            },
            global: {
                provide: { acl: { can: () => true } },
                mocks: { $t: (key: string) => key, $te: () => false },
                components: { 'sw-experience-studio-sidebar-tree-node': sidebarTreeNodeComponent },
                stubs: { 'mt-icon': true },
            },
        });
    }

    function highlightedTargets(): Element[] {
        return Array.from(document.querySelectorAll('.is--valid-drop, .is--invalid-drop'));
    }

    async function startDraggingFirstRow(tree: NonNullable<typeof wrapper>): Promise<void> {
        await tree.findAll(ROW)[0].trigger('mousedown', { buttons: 1 });
        jest.advanceTimersByTime(DRAG_START_DELAY_MS);
        await flushPromises();
    }

    /** @behavior */
    it('takes the free area after the rows instead of wrapping them', () => {
        wrapper = mountTree();
        const zone = wrapper.get(ROOT_DROP_ZONE);
        const content = wrapper.get('.sw-experience-studio-sidebar-tree__content');

        expect(content.element.lastElementChild).toBe(zone.element);
        expect(zone.classes()).toContain('is--droppable');
        expect(content.classes()).not.toContain('is--droppable');
        expect(zone.findAll(ROW)).toHaveLength(0);
    });

    /** @behavior */
    it('highlights one target at a time when the drag moves between a row and the free area', async () => {
        wrapper = mountTree();

        await startDraggingFirstRow(wrapper);
        await wrapper.get(ROOT_DROP_ZONE).trigger('mouseenter');

        expect(highlightedTargets()).toEqual([wrapper.get(ROOT_DROP_ZONE).element]);

        await wrapper.get(ROOT_DROP_ZONE).trigger('mouseleave');
        await wrapper.findAll(ROW)[1].trigger('mouseenter');

        expect(highlightedTargets()).toEqual([wrapper.findAll(ROW)[1].element]);
    });

    /** @characterization */
    it.each([
        [['only'], ['node', 'drop-zone']],
        [
            ['first', 'second', 'third'],
            [
                'node',
                'divider',
                'node',
                'divider',
                'node',
                'drop-zone',
            ],
        ],
    ])('puts a divider only between two root elements: %j', (elementIds, expectedOrder) => {
        wrapper = mountTree(elementIds);
        const kindOf = (child: Element): string => {
            if (child.matches(NODE)) {
                return 'node';
            }

            return child.matches(ROOT_DIVIDER) ? 'divider' : 'drop-zone';
        };

        expect(Array.from(wrapper.get('.sw-experience-studio-sidebar-tree__content').element.children).map(kindOf)).toEqual(
            expectedOrder,
        );
        expect(wrapper.findAll(NODE).every((node) => node.classes('is--root'))).toBe(true);
    });

    /** @characterization */
    it('keeps the divider out of the drop targets and inserts before the root row after it', async () => {
        wrapper = mountTree(['first', 'second', 'third']);
        const divider = wrapper.findAll(ROOT_DIVIDER)[1];

        expect(divider.classes()).not.toContain('is--droppable');
        expect(divider.element.children).toHaveLength(0);

        await startDraggingFirstRow(wrapper);
        await divider.trigger('mouseenter');

        expect(highlightedTargets()).toEqual([]);

        await wrapper.findAll(ROW)[2].trigger('mouseenter');
        document.dispatchEvent(new MouseEvent('mouseup'));
        await flushPromises();

        expect(wrapper.emitted('move-element')).toEqual([
            [{ elementId: 'first', newParentElementId: null, newSlotName: null, newIndex: 2 }],
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23932
     * @seeException Decided in this pull request: a drop that leaves the element where it is changes nothing,
     * so that target stays neutral and sends no move.
     */
    it('stays neutral and moves nothing when the last root element is dragged onto the free area', async () => {
        wrapper = mountTree();
        const tree = () => wrapper!.get('.sw-experience-studio-sidebar-tree');

        await wrapper.findAll(ROW)[1].trigger('mousedown', { buttons: 1 });
        jest.advanceTimersByTime(DRAG_START_DELAY_MS);
        await flushPromises();
        await wrapper.get(ROOT_DROP_ZONE).trigger('mouseenter');

        expect(wrapper.get(ROOT_DROP_ZONE).classes()).not.toContain('is--valid-drop');
        expect(tree().classes()).toContain('is--drop-without-effect');

        document.dispatchEvent(new MouseEvent('mouseup'));
        await flushPromises();

        expect(wrapper.emitted('move-element')).toBeUndefined();
        expect(tree().classes()).not.toContain('is--drop-without-effect');
    });

    /** @behavior */
    it('moves the element to the end of the layout exactly once when dropped on the free area', async () => {
        wrapper = mountTree();

        await startDraggingFirstRow(wrapper);
        await wrapper.get(ROOT_DROP_ZONE).trigger('mouseenter');
        document.dispatchEvent(new MouseEvent('mouseup'));
        await flushPromises();

        expect(wrapper.emitted('move-element')).toEqual([
            [{ elementId: 'first', newParentElementId: null, newSlotName: null, newIndex: null }],
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23932
     * @seeException Decided in this pull request: rows that shift during a drag move the target away from the pointer,
     * so the layout stays still and only marks where the element lands or that it cannot.
     */
    it('marks the free area the page rejects and holds the "not allowed" icon in it', async () => {
        wrapper = mountTree(['first', 'second'], () => false);

        await startDraggingFirstRow(wrapper);
        await wrapper.get(ROOT_DROP_ZONE).trigger('mouseenter');

        expect(wrapper.get(ROOT_DROP_ZONE).classes()).toContain('is--invalid-drop');
        expect(wrapper.get(ROOT_DROP_ZONE).get(`:scope > ${BLOCKED_ICON}`).attributes('name')).toBe('regular-ban');
    });

    /** @characterization */
    it('hands the mapping catalogue and the pending operations to every root element', async () => {
        wrapper = mountTree();
        const mappingCandidates = [{ path: 'product.name', label: 'Product name' }];
        const pendingElementOperations = [{ elementId: 'second', operation: 'delete' }];

        await wrapper.setProps({ mappingCandidates, pendingElementOperations } as never);

        const nodes = wrapper.findAllComponents(sidebarTreeNodeComponent);
        expect(nodes.map((node) => [node.props('mappingCandidates'), node.props('pendingElementOperations')])).toEqual([
            [mappingCandidates, pendingElementOperations],
            [mappingCandidates, pendingElementOperations],
        ]);
        expect(wrapper.findAll(NODE).map((node) => node.classes('is--pending-delete'))).toEqual([false, true]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23932
     * @seeException Decided in this pull request: the tree changes only once the server answers,
     * so a skeleton shows where a delete, duplicate or move lands instead of a stale or guessed tree.
     */
    it('shows a skeleton row with a divider where a pending move puts a root element and none for the hidden sources', async () => {
        wrapper = mountTree();
        await wrapper.setProps({
            pendingElementOperations: [
                { elementId: 'second', operation: 'move', target: { parentElementId: null, slotName: null, index: 0 } },
                { elementId: 'first', operation: 'move', target: { parentElementId: null, slotName: null, index: null } },
            ],
        } as never);
        const content = wrapper.get('.sw-experience-studio-sidebar-tree__content').element;
        const kinds = Array.from(content.children).map((part) =>
            [
                '__pending-row',
                '__root-divider',
                '-node',
                '__root-drop-zone',
            ].find((suffix) => part.matches(`[class*="sw-experience-studio-sidebar-tree${suffix}"]`)),
        );

        expect(kinds).toEqual([
            '__pending-row',
            '__root-divider',
            '-node',
            '-node',
            '__root-divider',
            '__pending-row',
            '__root-drop-zone',
        ]);
    });
});
