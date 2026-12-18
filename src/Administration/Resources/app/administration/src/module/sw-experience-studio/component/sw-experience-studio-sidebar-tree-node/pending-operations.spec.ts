import { resetCurrentDrag } from 'src/app/directive/dragdrop.directive';
import {
    ELEMENT_TYPES,
    ROW,
    mountSection,
    nodeOf,
    rowOf,
    startDragging,
    type TreeWrapper,
} from './drag-and-drop.spec/harness';

const NODE = '.sw-experience-studio-sidebar-tree-node';
const PENDING_COVER = '.sw-experience-studio-sidebar-tree-node__pending-cover';
const PENDING_ROW = '.sw-experience-studio-sidebar-tree-node__pending-row';
const SKELETON = '.sw-experience-studio-sidebar-tree-node__pending-bar';

/**
 * @behavior
 * @see https://github.com/shopware/shopware/pull/23932
 * @seeException Decided in this pull request: the tree changes only once the server answers,
 * so a skeleton shows where a delete, duplicate or move lands instead of a stale or guessed tree.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-sidebar-tree-node pending operations', () => {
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

    function ownPartsOf(elementId: string): Element[] {
        return Array.from(nodeOf(wrapper!, elementId).get(NODE).element.children);
    }

    /** @characterization */
    it('shows nothing pending without pending operations', () => {
        wrapper = mountSection();

        expect(wrapper.find(PENDING_COVER).exists()).toBe(false);
        expect(wrapper.find(PENDING_ROW).exists()).toBe(false);
        expect(wrapper.find('[inert]').exists()).toBe(false);
    });

    /** @behavior */
    it('covers an element and its children with a skeleton and takes them out of interaction while it is deleted', async () => {
        wrapper = mountSection();
        await wrapper.setProps({ pendingElementOperations: [{ elementId: 'section', operation: 'delete' }] });
        const section = wrapper.get(NODE);

        expect(section.classes()).toContain('is--pending-delete');
        expect(section.attributes('inert')).toBeDefined();
        expect(section.attributes('aria-busy')).toBe('true');
        expect(section.element.lastElementChild?.matches(PENDING_COVER)).toBe(true);
        expect(section.get(PENDING_COVER).findAll(SKELETON)).toHaveLength(1);
        expect(section.find('.sw-experience-studio-sidebar-tree-node__children').exists()).toBe(true);
        expect(nodeOf(wrapper, 'heading').classes()).not.toContain('is--pending-delete');
    });

    /** @characterization */
    it('does not start a drag from an element that is being deleted', async () => {
        wrapper = mountSection();
        await wrapper.setProps({ pendingElementOperations: [{ elementId: 'heading', operation: 'delete' }] });

        await startDragging(wrapper, 'heading');

        expect(document.body.querySelector(':scope > .is--drag-element')).toBeNull();
        expect(rowOf(wrapper, 'heading').classes()).not.toContain('is--dragging');
    });

    /** @behavior */
    it('puts one skeleton row per pending copy directly below the element, at its depth', async () => {
        wrapper = mountSection();
        await wrapper.setProps({
            pendingElementOperations: [
                { elementId: 'box', operation: 'duplicate' },
                { elementId: 'box', operation: 'duplicate' },
                { elementId: 'heading', operation: 'delete' },
            ],
        });
        const boxParts = ownPartsOf('box');

        expect(boxParts.map((part) => part.matches(PENDING_ROW))).toEqual([
            false,
            true,
            true,
        ]);
        expect(boxParts[0].matches(ROW)).toBe(true);
        expect(boxParts[1].querySelectorAll(SKELETON)).toHaveLength(1);
        expect(nodeOf(wrapper, 'box').classes()).not.toContain('is--pending-delete');
        expect(nodeOf(wrapper, 'wide').find(PENDING_ROW).exists()).toBe(false);
    });

    /** @characterization */
    it('separates the skeleton row of a root element like the tree separates root elements', async () => {
        wrapper = mountSection();
        await wrapper.setProps({ pendingElementOperations: [{ elementId: 'section', operation: 'duplicate' }] });
        const lastParts = Array.from(wrapper.get(NODE).element.children).slice(-2);

        expect(lastParts[0].matches('.sw-experience-studio-sidebar-tree-node__pending-divider')).toBe(true);
        expect(lastParts[1].matches(PENDING_ROW)).toBe(true);
    });

    /** @behavior */
    it('hides a moved element and puts a skeleton row at its target', async () => {
        wrapper = mountSection();
        await wrapper.setProps({
            pendingElementOperations: [
                {
                    elementId: 'heading',
                    operation: 'move',
                    target: { parentElementId: 'section', slotName: 'main', index: 1 },
                },
                {
                    elementId: 'text',
                    operation: 'move',
                    target: { parentElementId: 'section', slotName: 'main', index: null },
                },
            ],
        });
        const mainParts = Array.from(nodeOf(wrapper, 'box').get(NODE).element.parentElement?.children ?? []);

        expect(nodeOf(wrapper, 'heading').get(NODE).classes()).toContain('is--pending-move');
        expect(nodeOf(wrapper, 'heading').get(NODE).classes()).not.toContain('is--pending-delete');
        expect(nodeOf(wrapper, 'box').get(NODE).classes()).not.toContain('is--pending-move');
        expect(mainParts.map((part) => part.matches(PENDING_ROW))).toEqual([
            false,
            true,
            false,
            false,
            true,
        ]);
    });

    /** @behavior */
    it('replaces the row of an empty only slot by the skeleton row of an element moving into it', async () => {
        const SLOT_ROW = '.sw-experience-studio-sidebar-tree-node__slot-header';
        wrapper = mountSection();
        const emptyBox = nodeOf(wrapper, 'emptyBox');
        await emptyBox.get('.sw-experience-studio-sidebar-tree-node__toggle').trigger('click');

        expect(emptyBox.find(SLOT_ROW).exists()).toBe(true);

        await wrapper.setProps({
            pendingElementOperations: [
                {
                    elementId: 'heading',
                    operation: 'move',
                    target: { parentElementId: 'emptyBox', slotName: 'content', index: null },
                },
            ],
        });

        expect(emptyBox.find(SLOT_ROW).exists()).toBe(false);
        expect(emptyBox.findAll(PENDING_ROW)).toHaveLength(1);
    });

    /** @behavior */
    it('drops the skeletons once the page clears the pending operations', async () => {
        wrapper = mountSection();
        await wrapper.setProps({
            pendingElementOperations: [
                { elementId: 'box', operation: 'duplicate' },
                { elementId: 'heading', operation: 'delete' },
            ],
        });

        await wrapper.setProps({ pendingElementOperations: [] });

        expect(wrapper.find(PENDING_ROW).exists()).toBe(false);
        expect(wrapper.find(PENDING_COVER).exists()).toBe(false);
        expect(nodeOf(wrapper, 'heading').attributes('inert')).toBeUndefined();
    });
});
