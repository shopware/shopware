import type { ContentElementNode } from 'src/core/service/content-element.types';
import type { ContentLayoutEntity } from '../../util/content-layout-repository.util';
import { anchorLanguageId } from '../../util/element-settings.util';
import { countPendingMovesInto, type PendingElementOperation } from '../../util/pending-element-operation.util';
import { sidebarTreeDragState } from '../../util/sidebar-tree-drag-state.util';
import type { ContentSystemMappingCandidate } from 'src/core/service/api/content-system-mapping-candidate.api.service';
import type { SlotAddBlockerResolver } from '../sw-experience-studio-sidebar-tree-node';

import template from './sw-experience-studio-sidebar-tree.html.twig';
import './sw-experience-studio-sidebar-tree.scss';

interface AddElementPayload {
    parentElementId: string | null;
    slotName: string | null;
    anchorElement: HTMLElement | null;
}

interface MoveElementPayload {
    elementId: string;
    newParentElementId: string | null;
    newSlotName: string | null;
    newIndex: number | null;
}

/**
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    constants: {
        DRAG_GROUP: 'experience-studio-sidebar-tree',
    },

    inject: [
        'acl',
    ],

    props: {
        /** Languages the element labels are read in, the selected one first. */
        languageIdChain: {
            type: Array as PropType<string[]>,
            required: false,
            default: () => [anchorLanguageId()],
        },
        layout: {
            type: Object as PropType<ContentLayoutEntity | null>,
            required: false,
            default: null,
        },
        showBackButton: {
            type: Boolean,
            default: false,
        },
        selectedElementId: {
            type: String,
            required: false,
            default: null,
        },
        validateMoveTarget: {
            type: Function as unknown as PropType<((payload: MoveElementPayload) => boolean) | null>,
            required: false,
            default: null,
        },
        /** Page rule for a move that leaves the element where it is; such a target is neither offered nor forbidden. */
        isMoveWithoutEffect: {
            type: Function as PropType<(payload: MoveElementPayload) => boolean>,
            required: false,
        },
        getSlotAddBlocker: {
            type: Function as PropType<SlotAddBlockerResolver>,
            required: false,
        },
        /** Catalogue that names the inline mapping tokens in element labels. */
        mappingCandidates: {
            type: Array as PropType<ContentSystemMappingCandidate[]>,
            required: false,
            default: () => [],
        },
        pendingElementOperations: {
            type: Array as PropType<PendingElementOperation[]>,
            required: false,
            default: () => [],
        },
    },

    emits: [
        'back',
        'select-element',
        'add-element',
        'duplicate-element',
        'delete-element',
        'move-element',
    ],

    computed: {
        panelTitle(): string {
            return this.layout?.name || this.$t('sw-experience-studio.detail.sidebarTree.title');
        },

        layoutElements(): ContentElementNode[] {
            return this.layout?.layout ?? [];
        },

        hasElements(): boolean {
            return this.layoutElements.length > 0;
        },

        allowEdit(): boolean {
            return this.acl.can('experience_studio.editor');
        },

        isOverDropTargetWithoutEffect(): boolean {
            return sidebarTreeDragState.isOverTargetWithoutEffect;
        },

        dropBlockedReason(): string {
            return sidebarTreeDragState.dropBlockedReason ? this.$t(sidebarTreeDragState.dropBlockedReason) : '';
        },
    },

    methods: {
        /** A divider separates a root element from one above it; an element hidden by its pending move counts as gone. */
        hasDividerBefore(index: number): boolean {
            const isMovedAway = (element: ContentElementNode) =>
                this.pendingElementOperations.some(
                    (pending) => pending.operation === 'move' && pending.elementId === element.id,
                );

            return (
                !isMovedAway(this.layoutElements[index]) &&
                this.layoutElements.slice(0, index).some((element) => !isMovedAway(element))
            );
        },

        /** Placeholder rows to show before the root element at `index`, or at the end of the tree for `null`. */
        pendingMoveCount(index: number | null): number {
            const list = { parentElementId: null, slotName: null, siblingCount: this.layoutElements.length };

            return countPendingMovesInto(this.pendingElementOperations, list, index);
        },

        onSelectElement(elementId: string): void {
            this.$emit('select-element', elementId);
        },

        onAddElement(payload: AddElementPayload): void {
            this.$emit('add-element', payload);
        },

        onAddRootElement(event: MouseEvent): void {
            this.$emit('add-element', {
                parentElementId: null,
                slotName: null,
                anchorElement: event.currentTarget as HTMLElement | null,
            });
        },

        onDuplicateElement(elementId: string): void {
            this.$emit('duplicate-element', elementId);
        },

        onDeleteElement(elementId: string): void {
            this.$emit('delete-element', elementId);
        },

        onMoveElement(payload: MoveElementPayload): void {
            this.$emit('move-element', payload);
        },

        validateMoveDrop(
            dragData: { elementId: string } | null,
            dropData: Omit<MoveElementPayload, 'elementId'> | null,
        ): boolean {
            if (!this.allowEdit || !dragData || !dropData) {
                return false;
            }

            const payload = {
                elementId: dragData.elementId,
                newParentElementId: dropData.newParentElementId,
                newSlotName: dropData.newSlotName,
                newIndex: dropData.newIndex,
            };

            if (this.isMoveWithoutEffect?.(payload) === true) {
                return false;
            }

            return typeof this.validateMoveTarget === 'function' ? this.validateMoveTarget(payload) : true;
        },

        /** Without its own `onDrop`: the dragged tree node already emits the move with this drop data. */
        rootDropConfig() {
            return {
                dragGroup: (this.$options.constants as { DRAG_GROUP: string }).DRAG_GROUP,
                data: {
                    newParentElementId: null,
                    newSlotName: null,
                    newIndex: null,
                },
                // eslint-disable-next-line @typescript-eslint/unbound-method
                validateDrop: this.validateMoveDrop,
            };
        },
    },
});
