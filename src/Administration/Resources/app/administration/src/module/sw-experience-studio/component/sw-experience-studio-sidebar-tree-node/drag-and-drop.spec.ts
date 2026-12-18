import { resetCurrentDrag } from 'src/app/directive/dragdrop.directive';
import {
    ELEMENT_TYPES,
    DRAG_START_DELAY_MS,
    DRAG_HOVER_EXPAND_DELAY_MS,
    ROW,
    SLOT_ROW,
    SLIM_DROP_ZONE,
    BLOCKED_ICON,
    TREE_DRAG_ACTIVE,
    TOOLTIP_DELAY_MS,
    mountSection,
    nodeOf,
    rowOf,
    slotRow,
    toggle,
    isWideExpanded,
    startDragging,
    dragPreview,
    isTooltipOpen,
    drop,
    waitForHoverExpand,
    type TreeWrapper,
} from './drag-and-drop.spec/harness';

/**
 * @behavior
 * @see https://github.com/shopware/shopware/pull/23932
 * @seeException Decided in this pull request: rows that shift during a drag move the target away from the pointer,
 * so the layout stays still and only marks where the element lands or that it cannot.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-sidebar-tree-node drag and drop', () => {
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

    /** @behavior */
    it('makes each slot row a drop target and keeps only a slim zone after a single slot', async () => {
        wrapper = mountSection();
        const box = nodeOf(wrapper, 'box');
        await toggle(wrapper, 'box');

        expect(wrapper.findAll(SLOT_ROW).map((row) => [row.text(), row.classes('is--droppable')])).toEqual([
            ['header', true],
            ['main', true],
        ]);
        expect(wrapper.findAll(SLIM_DROP_ZONE)).toHaveLength(1);
        expect(box.find(SLOT_ROW).exists()).toBe(false);
        expect(box.get(SLIM_DROP_ZONE).classes()).toContain('is--droppable');
        expect(box.get('.sw-experience-studio-sidebar-tree-node__slot').element.lastElementChild).toBe(
            box.get(SLIM_DROP_ZONE).element,
        );
    });

    /** @characterization */
    it('appends to the slot whose row receives the drop', async () => {
        wrapper = mountSection();

        await startDragging(wrapper, 'heading');
        await slotRow(wrapper, 'main').trigger('mouseenter');

        expect(slotRow(wrapper, 'main').classes()).toContain('is--valid-drop');
        expect(slotRow(wrapper, 'main').classes()).not.toContain('is--invalid-drop');

        await drop();

        expect(wrapper.emitted('move-element')).toEqual([
            [{ elementId: 'heading', newParentElementId: 'section', newSlotName: 'main', newIndex: null }],
        ]);
    });

    /** @characterization */
    it('appends to the only slot through the slim zone after its children', async () => {
        wrapper = mountSection();
        await toggle(wrapper, 'box');

        await startDragging(wrapper, 'heading');
        await wrapper.get(SLIM_DROP_ZONE).trigger('mouseenter');

        expect(wrapper.get(SLIM_DROP_ZONE).classes()).toContain('is--valid-drop');

        await drop();

        expect(wrapper.emitted('move-element')).toEqual([
            [{ elementId: 'heading', newParentElementId: 'box', newSlotName: 'content', newIndex: null }],
        ]);
    });

    /** @characterization */
    it('appends to an empty nested single-slot element through the row of its slot', async () => {
        wrapper = mountSection();
        await toggle(wrapper, 'emptyBox');
        const contentRow = () => nodeOf(wrapper!, 'emptyBox').get(SLOT_ROW);

        expect(nodeOf(wrapper, 'emptyBox').find(SLIM_DROP_ZONE).exists()).toBe(false);

        await startDragging(wrapper, 'heading');
        await contentRow().trigger('mouseenter');

        expect(contentRow().classes()).toContain('is--valid-drop');

        await drop();

        expect(wrapper.emitted('move-element')).toEqual([
            [{ elementId: 'heading', newParentElementId: 'emptyBox', newSlotName: 'content', newIndex: null }],
        ]);
    });

    /** @behavior */
    it('marks the slot rows that hold elements, whose drop shows after the elements that follow the row', async () => {
        wrapper = mountSection();
        await toggle(wrapper, 'emptyBox');

        expect(slotRow(wrapper, 'main').classes()).toContain('is--filled');
        expect(slotRow(wrapper, 'main').element.nextElementSibling?.classList).toContain(
            'sw-experience-studio-sidebar-tree-node__slot-elements',
        );
        expect(nodeOf(wrapper, 'emptyBox').get(SLOT_ROW).classes()).not.toContain('is--filled');
    });

    /** @characterization */
    it('inserts before the element whose row receives the drop', async () => {
        wrapper = mountSection();

        await startDragging(wrapper, 'heading');
        await rowOf(wrapper, 'wide').trigger('mouseenter');

        expect(rowOf(wrapper, 'wide').classes()).toContain('is--valid-drop');

        await drop();

        expect(wrapper.emitted('move-element')).toEqual([
            [{ elementId: 'heading', newParentElementId: 'section', newSlotName: 'main', newIndex: 1 }],
        ]);
    });

    /** @behavior */
    it.each([
        ['a slot row', (tree: TreeWrapper) => slotRow(tree, 'main')],
        ['the slim zone after a single slot', (tree: TreeWrapper) => tree.get(SLIM_DROP_ZONE)],
        ['an element row', (tree: TreeWrapper) => rowOf(tree, 'wide')],
    ])('marks %s the page rejects and shows the "not allowed" icon in it', async (_label, targetOf) => {
        const validateMoveTarget = jest.fn(() => false);
        wrapper = mountSection(validateMoveTarget);
        await toggle(wrapper, 'box');

        await startDragging(wrapper, 'heading');
        await targetOf(wrapper).trigger('mouseenter');

        expect(validateMoveTarget).toHaveBeenCalledWith(expect.objectContaining({ elementId: 'heading' }));
        expect(targetOf(wrapper).classes()).toContain('is--invalid-drop');
        expect(targetOf(wrapper).classes()).not.toContain('is--valid-drop');
        expect(targetOf(wrapper).get(`:scope > ${BLOCKED_ICON}`).attributes('name')).toBe('regular-ban');

        await drop();

        expect(wrapper.emitted('move-element')).toBeUndefined();
    });

    describe('while a drag runs', () => {
        /** @behavior */
        it('marks every node only while a drag runs, which makes the slim drop zones reachable', async () => {
            wrapper = mountSection();
            const nodes = () => wrapper!.findAll('.sw-experience-studio-sidebar-tree-node');

            expect(nodes().some((node) => node.classes(TREE_DRAG_ACTIVE))).toBe(false);

            await startDragging(wrapper, 'heading');

            expect(nodes().every((node) => node.classes(TREE_DRAG_ACTIVE))).toBe(true);

            await drop();

            expect(nodes().some((node) => node.classes(TREE_DRAG_ACTIVE))).toBe(false);
        });

        /** @characterization */
        it('turns the drag preview into a chip beside the pointer', async () => {
            wrapper = mountSection();

            await startDragging(wrapper, 'heading');

            // jsdom places the row at 0/0, so the directive puts the preview there and the grab point is the offset.
            expect(dragPreview().style.width).toBe('');
            expect(dragPreview().style.transform).toBe('translate(66px, 36px)');
        });

        /** @characterization */
        it('carries no native tooltip into the drag preview', async () => {
            wrapper = mountSection();

            expect(rowOf(wrapper, 'heading').find('[title]').exists()).toBe(false);

            await startDragging(wrapper, 'heading');

            expect(dragPreview().querySelector('[title]')).toBeNull();
            expect(dragPreview().textContent).toContain('Winter sale');
        });

        /** @characterization */
        it('moves the preview of a touch drag to the finger', async () => {
            wrapper = mountSection();

            await rowOf(wrapper, 'heading').trigger('touchstart', { touches: [{ pageX: 50, pageY: 20 }] });
            jest.advanceTimersByTime(DRAG_START_DELAY_MS);
            await flushPromises();

            expect(dragPreview().style.width).toBe('');
            expect(dragPreview().style.transform).toBe('translate(66px, 36px)');
            expect(wrapper.get('.sw-experience-studio-sidebar-tree-node').classes()).toContain(TREE_DRAG_ACTIVE);
        });

        /** @characterization */
        it('opens no tooltip and measures no truncation', async () => {
            wrapper = mountSection();
            const addButton = () => wrapper!.get(`${SLOT_ROW} .sw-experience-studio-sidebar-tree-node__add`);
            const name = () => wrapper!.get(ROW).get('.sw-experience-studio-sidebar-tree-node__name');
            const slotTitle = () => wrapper!.get(`${SLOT_ROW} .sw-experience-studio-sidebar-tree-node__slot-title`);
            const typeIcon = () => wrapper!.get(ROW).get('.sw-experience-studio-sidebar-tree-node__type-icon-box');
            Object.defineProperty(name().element, 'scrollWidth', { value: 200 });
            Object.defineProperty(slotTitle().element, 'scrollWidth', { value: 200 });

            await startDragging(wrapper, 'heading');
            await addButton().trigger('mouseover');
            await typeIcon().trigger('mouseover');
            jest.advanceTimersByTime(TOOLTIP_DELAY_MS);
            await name().trigger('pointerenter');
            await slotTitle().trigger('pointerenter');
            await flushPromises();

            expect(isTooltipOpen(addButton())).toBe(false);
            expect(isTooltipOpen(typeIcon())).toBe(false);
            expect(name().attributes('aria-describedby')).toBeUndefined();
            expect(slotTitle().attributes('aria-describedby')).toBeUndefined();

            await drop();
            await addButton().trigger('mouseover');
            jest.advanceTimersByTime(TOOLTIP_DELAY_MS);
            await flushPromises();

            expect(isTooltipOpen(addButton())).toBe(true);

            await typeIcon().trigger('mouseover');
            jest.advanceTimersByTime(TOOLTIP_DELAY_MS);
            await flushPromises();

            expect(isTooltipOpen(typeIcon())).toBe(true);
        });
    });

    describe('hovering a collapsed element', () => {
        /** @characterization */
        it('expands it after a short delay', async () => {
            wrapper = mountSection();

            await startDragging(wrapper, 'heading');
            await rowOf(wrapper, 'wide').trigger('mouseenter');
            await waitForHoverExpand(DRAG_HOVER_EXPAND_DELAY_MS - 1);

            expect(isWideExpanded(wrapper)).toBe(false);

            await waitForHoverExpand(1);

            expect(isWideExpanded(wrapper)).toBe(true);
            expect(rowOf(wrapper, 'wide').classes()).toContain('is--valid-drop');
        });

        /** @characterization */
        it('expands a nested element that is collapsed only for its depth', async () => {
            wrapper = mountSection();

            await startDragging(wrapper, 'heading');
            await rowOf(wrapper, 'box').trigger('mouseenter');
            await waitForHoverExpand();

            expect(nodeOf(wrapper, 'box').find(SLIM_DROP_ZONE).exists()).toBe(true);
        });

        /** @characterization */
        it.each([
            [
                'leaves it',
                async (tree: TreeWrapper) => {
                    await rowOf(tree, 'wide').trigger('mouseleave');
                },
            ],
            ['drops on it', drop],
            [
                'moves on to an expanded element',
                async (tree: TreeWrapper) => {
                    // The first row belongs to the root section, which is expanded.
                    await tree.get(ROW).trigger('mouseenter');
                },
            ],
        ])('keeps it collapsed when the drag %s before the delay', async (_label, interrupt) => {
            wrapper = mountSection();

            await startDragging(wrapper, 'heading');
            await rowOf(wrapper, 'wide').trigger('mouseenter');
            await waitForHoverExpand(DRAG_HOVER_EXPAND_DELAY_MS - 1);
            await interrupt(wrapper);
            await waitForHoverExpand();

            expect(isWideExpanded(wrapper)).toBe(false);
        });

        /** @characterization */
        it('drops the pending expand when the dragged element is removed', async () => {
            const setTimeoutSpy = jest.spyOn(window, 'setTimeout');
            const clearTimeoutSpy = jest.spyOn(window, 'clearTimeout');
            wrapper = mountSection();

            await startDragging(wrapper, 'heading');
            await rowOf(wrapper, 'wide').trigger('mouseenter');
            const expandCall = setTimeoutSpy.mock.calls.findIndex(([, delay]) => delay === DRAG_HOVER_EXPAND_DELAY_MS);
            const expandTimeout = setTimeoutSpy.mock.results[expandCall].value as number;

            wrapper.unmount();
            wrapper = null;

            expect(clearTimeoutSpy).toHaveBeenCalledWith(expandTimeout);

            setTimeoutSpy.mockRestore();
            clearTimeoutSpy.mockRestore();
        });
    });
});
