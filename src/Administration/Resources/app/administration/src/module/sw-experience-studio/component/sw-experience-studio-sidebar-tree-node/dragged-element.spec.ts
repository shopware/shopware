import { flushPromises, type VueWrapper } from '@vue/test-utils';
import { resetCurrentDrag } from 'src/app/directive/dragdrop.directive';
import { sidebarTreeDragState } from '../../util/sidebar-tree-drag-state.util';
import {
    ELEMENT_TYPES,
    SLIM_DROP_ZONE,
    drop,
    mountSection,
    nodeOf,
    rowOf,
    startDragging,
    type TreeWrapper,
} from './drag-and-drop.spec/harness';

const NODE = '.sw-experience-studio-sidebar-tree-node';
const CHILDREN = '.sw-experience-studio-sidebar-tree-node__children';
const TOGGLE = '.sw-experience-studio-sidebar-tree-node__toggle';

/**
 * @behavior
 * @see https://github.com/shopware/shopware/pull/23932
 * @seeException Decided in this pull request: rows that shift during a drag move the target away from the pointer,
 * so the layout stays still and only marks where the element lands or that it cannot.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-sidebar-tree-node dragged element', () => {
    let getStore: jest.SpyInstance;
    let wrapper: TreeWrapper | null = null;

    beforeEach(() => {
        jest.useFakeTimers();
        getStore = jest.spyOn(Shopware.Store, 'get').mockReturnValue({
            getByName: (name: string) => ELEMENT_TYPES[name] ?? null,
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

    function ownChildrenOf(node: VueWrapper): HTMLElement {
        const children = Array.from(node.get(NODE).element.children).find((child) => child.matches(CHILDREN));

        if (!(children instanceof HTMLElement)) {
            throw new Error('The element is collapsed');
        }

        return children;
    }

    function areChildrenShown(node: VueWrapper): boolean {
        return ownChildrenOf(node).style.visibility !== 'hidden';
    }

    async function mountWithOpenBoxes(): Promise<TreeWrapper> {
        const tree = mountSection();
        await rowOf(tree, 'box').get(TOGGLE).trigger('click');
        await rowOf(tree, 'emptyBox').get(TOGGLE).trigger('click');

        return tree;
    }

    /** @behavior */
    it('hides the children of the dragged element and brings them back unchanged after the drop', async () => {
        wrapper = await mountWithOpenBoxes();

        expect(areChildrenShown(nodeOf(wrapper, 'box'))).toBe(true);

        await startDragging(wrapper, 'box');

        expect(sidebarTreeDragState.draggedElementId).toBe('box');
        expect(areChildrenShown(nodeOf(wrapper, 'box'))).toBe(false);
        // Hidden, not removed: the children keep their space, so nothing below moves.
        expect(ownChildrenOf(nodeOf(wrapper, 'box')).style.display).toBe('');
        expect(nodeOf(wrapper, 'text').exists()).toBe(true);

        await drop();

        expect(sidebarTreeDragState.draggedElementId).toBeNull();
        expect(areChildrenShown(nodeOf(wrapper, 'box'))).toBe(true);
        expect(nodeOf(wrapper, 'text').exists()).toBe(true);
    });

    /** @behavior */
    it('covers the row and the children of the dragged element with one placeholder', async () => {
        wrapper = await mountWithOpenBoxes();
        const draggedNode = () => nodeOf(wrapper!, 'box').get(NODE);

        expect(draggedNode().classes()).not.toContain('is--dragged');

        await startDragging(wrapper, 'box');

        expect(draggedNode().classes()).toContain('is--dragged');
        expect(nodeOf(wrapper, 'emptyBox').get(NODE).classes()).not.toContain('is--dragged');
        expect(wrapper.get(NODE).classes()).not.toContain('is--dragged');

        await drop();

        expect(draggedNode().classes()).not.toContain('is--dragged');
    });

    /** @behavior */
    it('keeps the children of its siblings and of its parent visible', async () => {
        wrapper = await mountWithOpenBoxes();

        await startDragging(wrapper, 'box');

        expect(areChildrenShown(nodeOf(wrapper, 'emptyBox'))).toBe(true);
        expect(areChildrenShown(wrapper as unknown as VueWrapper)).toBe(true);
    });

    /** @characterization */
    it('starts a drag only after the press delay and leaves a shorter press a click that selects', async () => {
        wrapper = mountSection();
        const row = rowOf(wrapper, 'heading');

        await row.trigger('mousedown', { buttons: 1 });
        jest.advanceTimersByTime(249);
        await drop();
        await row.trigger('click');

        expect(sidebarTreeDragState.isActive).toBe(false);
        expect(document.body.querySelector(':scope > .is--drag-element')).toBeNull();
        expect(wrapper.emitted('select-element')).toEqual([['heading']]);

        await row.trigger('mousedown', { buttons: 1 });
        jest.advanceTimersByTime(250);
        await flushPromises();

        expect(sidebarTreeDragState.isActive).toBe(true);
    });

    // Rows are positioned for their insert line, which would outrank the directive's own positioning of the preview.
    /** @characterization */
    it('ends the drag state when a touch drag is cancelled, and only once', async () => {
        wrapper = await mountWithOpenBoxes();
        await startDragging(wrapper, 'box');

        document.dispatchEvent(new Event('touchcancel'));
        await flushPromises();

        expect(sidebarTreeDragState.isActive).toBe(false);
        expect(sidebarTreeDragState.draggedElementId).toBeNull();
        expect(areChildrenShown(nodeOf(wrapper, 'box'))).toBe(true);

        sidebarTreeDragState.isActive = true;
        document.dispatchEvent(new Event('touchcancel'));

        expect(sidebarTreeDragState.isActive).toBe(true);
        sidebarTreeDragState.isActive = false;
    });

    /** @characterization */
    it('stops listening for a cancelled touch drag after the drop', async () => {
        wrapper = mountSection();
        await startDragging(wrapper, 'heading');
        await drop();

        sidebarTreeDragState.isActive = true;
        document.dispatchEvent(new Event('touchcancel'));

        expect(sidebarTreeDragState.isActive).toBe(true);
        sidebarTreeDragState.isActive = false;
    });

    /** @behavior */
    it('marks the row the pointer already rests on when the drag starts', async () => {
        wrapper = mountSection();
        const hoveredRow = rowOf(wrapper, 'wide').element;
        const querySelectorAll = document.querySelectorAll.bind(document);
        const hover = jest
            .spyOn(document, 'querySelectorAll')
            .mockImplementation((selector: string) =>
                selector === ':hover' ? ([hoveredRow] as never) : querySelectorAll(selector),
            );

        await startDragging(wrapper, 'heading');
        hover.mockRestore();

        expect(hoveredRow.classList).toContain('is--valid-drop');
    });

    /** @characterization */
    it.each(['Enter', ' '])('selects the element when %j is pressed on its row', async (key) => {
        wrapper = mountSection();

        await rowOf(wrapper, 'heading').trigger('keydown', { key });

        expect(wrapper.emitted('select-element')).toEqual([['heading']]);
    });

    /** @behavior */
    it('positions the drag preview out of the flow itself', async () => {
        wrapper = mountSection();

        await startDragging(wrapper, 'heading');

        const preview = document.body.querySelector<HTMLElement>(':scope > .is--drag-element');
        expect(preview?.style.position).toBe('absolute');
    });

    /** @behavior */
    it('adds no layout-changing class or style to the slim drop zones when a drag starts', async () => {
        wrapper = await mountWithOpenBoxes();
        const zoneStates = () => wrapper!.findAll(SLIM_DROP_ZONE).map((zone) => [zone.classes(), zone.attributes('style')]);
        const atRest = zoneStates();

        await startDragging(wrapper, 'heading');

        expect(zoneStates()).toEqual(atRest);
    });
});
