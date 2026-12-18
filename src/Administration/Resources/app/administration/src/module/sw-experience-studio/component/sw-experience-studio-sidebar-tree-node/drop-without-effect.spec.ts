import { resetCurrentDrag } from 'src/app/directive/dragdrop.directive';
import {
    ELEMENT_TYPES,
    SLIM_DROP_ZONE,
    mountSection,
    nodeOf,
    rowOf,
    slotRow,
    toggle,
    isWideExpanded,
    startDragging,
    drop,
    waitForHoverExpand,
    type TreeWrapper,
} from './drag-and-drop.spec/harness';

/**
 * @behavior
 * @see https://github.com/shopware/shopware/pull/23932
 * @seeException Decided in this pull request: a drop that leaves the element where it is changes nothing,
 * so that target stays neutral and sends no move, while a real move the page rejects is marked as forbidden.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-sidebar-tree-node drop without effect', () => {
    let getStore: jest.SpyInstance;
    let wrapper: TreeWrapper | null = null;
    const NEUTRAL = 'is--drop-without-effect';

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

    function isNeutral(tree: TreeWrapper): boolean {
        return tree.findAll('.sw-experience-studio-sidebar-tree-node').every((node) => node.classes(NEUTRAL));
    }

    /** @behavior */
    it.each([
        ['its own row', 'heading', (tree: TreeWrapper) => rowOf(tree, 'heading')],
        ['the row of its next sibling', 'box', (tree: TreeWrapper) => rowOf(tree, 'wide')],
        ['the row of its slot while it is the last element', 'heading', (tree: TreeWrapper) => slotRow(tree, 'header')],
        [
            'the slim zone of its parent while it is the last element',
            'text',
            (tree: TreeWrapper) => nodeOf(tree, 'box').get(SLIM_DROP_ZONE),
        ],
    ])('stays neutral and moves nothing on %s', async (_label, draggedId, targetOf) => {
        const validateMoveTarget = jest.fn(() => true);
        wrapper = mountSection(validateMoveTarget);
        await toggle(wrapper, 'box');

        await startDragging(wrapper, draggedId);
        await targetOf(wrapper).trigger('mouseenter');

        expect(targetOf(wrapper).classes()).not.toContain('is--valid-drop');
        expect(isNeutral(wrapper)).toBe(true);
        expect(validateMoveTarget).not.toHaveBeenCalled();

        await drop();

        expect(wrapper.emitted('move-element')).toBeUndefined();
        expect(isNeutral(wrapper)).toBe(false);
    });

    /** @behavior */
    it('offers the targets around it as usual', async () => {
        wrapper = mountSection();

        await startDragging(wrapper, 'wide');
        await rowOf(wrapper, 'wide').trigger('mouseenter');

        expect(isNeutral(wrapper)).toBe(true);

        await rowOf(wrapper, 'wide').trigger('mouseleave');

        expect(isNeutral(wrapper)).toBe(false);

        await rowOf(wrapper, 'box').trigger('mouseenter');

        expect(isNeutral(wrapper)).toBe(false);
        expect(rowOf(wrapper, 'box').classes()).toContain('is--valid-drop');

        await drop();

        expect(wrapper.emitted('move-element')).toEqual([
            [{ elementId: 'wide', newParentElementId: 'section', newSlotName: 'main', newIndex: 0 }],
        ]);
    });

    /** @characterization */
    it('appends to its slot while another element is the last one', async () => {
        wrapper = mountSection();

        await startDragging(wrapper, 'box');
        await slotRow(wrapper, 'main').trigger('mouseenter');

        expect(isNeutral(wrapper)).toBe(false);
        expect(slotRow(wrapper, 'main').classes()).toContain('is--valid-drop');
    });

    /** @behavior */
    it('is forbidden, not neutral, when the page rejects a real move', async () => {
        wrapper = mountSection(() => false);

        await startDragging(wrapper, 'heading');
        await slotRow(wrapper, 'main').trigger('mouseenter');

        expect(isNeutral(wrapper)).toBe(false);
        expect(slotRow(wrapper, 'main').classes()).toContain('is--invalid-drop');
    });

    /** @characterization */
    it('still opens a collapsed element the drag hovers', async () => {
        wrapper = mountSection();

        await startDragging(wrapper, 'box');
        await rowOf(wrapper, 'wide').trigger('mouseenter');
        await waitForHoverExpand();

        expect(isWideExpanded(wrapper)).toBe(true);
    });

    /** @characterization */
    it('treats every target as a real move without a rule from the page', async () => {
        wrapper = mountSection();
        await wrapper.setProps({ isMoveWithoutEffect: undefined });

        await startDragging(wrapper, 'heading');
        await slotRow(wrapper, 'header').trigger('mouseenter');

        expect(isNeutral(wrapper)).toBe(false);
        expect(slotRow(wrapper, 'header').classes()).toContain('is--valid-drop');
    });
});
