/**
 * A duplicate, delete or move of an element that the page has requested but not yet applied.
 * A move names its `target`; its `index` counts in the target list as it is before the move, `null` appends.
 *
 * @private
 * @sw-package discovery
 */
export type PendingElementOperation = {
    elementId: string;
    operation: 'duplicate' | 'delete' | 'move';
    target?: { parentElementId: string | null; slotName: string | null; index: number | null };
};

type ElementList = { parentElementId: string | null; slotName: string | null; siblingCount: number };

/**
 * Counts the pending moves that will insert an element before `index` of the given element list.
 * An `index` of `null` asks for the end of the list, which also collects moves aimed past its last element.
 *
 * @private
 * @sw-package discovery
 */
export function countPendingMovesInto(
    operations: PendingElementOperation[],
    list: ElementList,
    index: number | null,
): number {
    return operations.filter(({ target }) => {
        if (!target || target.parentElementId !== list.parentElementId || target.slotName !== list.slotName) {
            return false;
        }

        if (index === null) {
            return target.index === null || target.index >= list.siblingCount;
        }

        return target.index === index;
    }).length;
}
