import { mount } from '@vue/test-utils';
import type { ContentElementNode } from 'src/core/service/content-element.types';
import { resetCurrentDrag } from 'src/app/directive/dragdrop.directive';
import { sidebarTreeDragState } from '../../util/sidebar-tree-drag-state.util';
import sidebarTreeNodeComponent from '../sw-experience-studio-sidebar-tree-node';
import sidebarTreeComponent from './index';

const DRAG_START_DELAY_MS = 250;
const BLOCKED_REASON = 'sw-experience-studio.detail.sidebarTree.itemBindingMoveBlocked';
const ROW = '.sw-experience-studio-sidebar-tree-node__element';
const ROOT_DROP_ZONE = '.sw-experience-studio-sidebar-tree__root-drop-zone';
const REASON = '.sw-experience-studio-sidebar-tree__drop-blocked-reason';

describe('module/sw-experience-studio/component/sw-experience-studio-sidebar-tree drop blocked reason', () => {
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

    /** Stands in for the page, which names the reason while it rejects the hovered target: here the free area. */
    function validateMoveTarget(payload: { newIndex: number | null }): boolean {
        if (payload.newIndex === null) {
            sidebarTreeDragState.dropBlockedReason = BLOCKED_REASON;

            return false;
        }

        return true;
    }

    function mountTree() {
        const layout = {
            name: 'Layout',
            layout: [
                { id: 'first', component: 'Sw:Text' },
                { id: 'second', component: 'Sw:Text' },
            ] as ContentElementNode[],
        };

        return mount(sidebarTreeComponent, {
            attachTo: document.body,
            props: {
                layout: layout as never,
                validateMoveTarget,
                isMoveWithoutEffect: () => false,
            },
            global: {
                provide: { acl: { can: () => true } },
                mocks: { $t: (key: string) => `translated ${key}`, $te: () => false },
                components: { 'sw-experience-studio-sidebar-tree-node': sidebarTreeNodeComponent },
                stubs: { 'mt-icon': true },
            },
        });
    }

    async function startDraggingFirstRow(tree: NonNullable<typeof wrapper>): Promise<void> {
        await tree.findAll(ROW)[0].trigger('mousedown', { buttons: 1 });
        jest.advanceTimersByTime(DRAG_START_DELAY_MS);
        await flushPromises();
    }

    it('keeps an empty status region rendered while no target is blocked for a reason', () => {
        wrapper = mountTree();
        const reason = wrapper.get(REASON);

        expect(reason.attributes('role')).toBe('status');
        expect(reason.text()).toBe('');
        expect(reason.classes()).not.toContain('is--visible');
    });

    it('explains the blocked target while the drag hovers it and forgets it on leaving', async () => {
        wrapper = mountTree();
        await startDraggingFirstRow(wrapper);

        await wrapper.get(ROOT_DROP_ZONE).trigger('mouseenter');

        expect(wrapper.get(ROOT_DROP_ZONE).classes()).toContain('is--invalid-drop');
        expect(wrapper.get(REASON).text()).toBe(`translated ${BLOCKED_REASON}`);
        expect(wrapper.get(REASON).classes()).toContain('is--visible');

        await wrapper.get(ROOT_DROP_ZONE).trigger('mouseleave');

        expect(wrapper.get(REASON).text()).toBe('');
    });

    it('forgets the reason when the element is dropped on the blocked target', async () => {
        wrapper = mountTree();
        await startDraggingFirstRow(wrapper);
        await wrapper.get(ROOT_DROP_ZONE).trigger('mouseenter');

        document.dispatchEvent(new MouseEvent('mouseup'));
        await flushPromises();

        expect(wrapper.get(REASON).text()).toBe('');
        expect(wrapper.emitted('move-element')).toBeUndefined();
    });
});
