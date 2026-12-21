import { reactive } from 'vue';

/**
 * Drag state shared by the sidebar tree and all its nodes; like the drag directive's own state, there is only one
 * drag at a time.
 *
 * @private
 * @sw-package discovery
 */
export const sidebarTreeDragState = reactive({
    isActive: false,
    draggedElementId: null as string | null,
    /** The hovered drop target would leave the dragged element where it is, so it shows neither as valid nor as forbidden. */
    isOverTargetWithoutEffect: false,
    /** Snippet key explaining why the hovered drop target rejects the drop, when the page's move validation names one. */
    dropBlockedReason: null as string | null,
});

/**
 * Forgets what was known about the drop target the drag hovered.
 *
 * @private
 * @sw-package discovery
 */
export function clearDropTarget(): void {
    sidebarTreeDragState.isOverTargetWithoutEffect = false;
    sidebarTreeDragState.dropBlockedReason = null;
}

/**
 * Announces the drop zone the pointer already rests on when a drag starts. The drag directive learns of a drop zone
 * only from the pointer entering it, which does not happen for the zone reached during the press delay.
 * The dragged element itself stays unannounced, as it would without having left it.
 *
 * @private
 * @sw-package discovery
 */
export function announceHoveredDropZones(draggedElement: HTMLElement): void {
    document.querySelectorAll(':hover').forEach((hovered) => {
        if (!hovered.contains(draggedElement) && !draggedElement.contains(hovered)) {
            hovered.dispatchEvent(new MouseEvent('mouseenter'));
        }
    });
}
