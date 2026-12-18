import type { ContentSystemLayoutLabelData } from 'src/core/service/api/content-system-layout-label.api.service';
import type { LayoutItemLabelChange } from './layout-overview-label.util';

/**
 * A change of the labels of items that the merchant asks for: add a label, create a label and add it, or remove a
 * label.
 *
 * @private
 * @sw-package discovery
 */
export type LayoutLabelRequest =
    | { action: 'assign'; labelId: string }
    | { action: 'create'; label: ContentSystemLayoutLabelData }
    | { action: 'unassign'; labelId: string };

/**
 * What the server answered to a change of labels.
 *
 * @private
 * @sw-package discovery
 */
export interface LayoutLabelChangeResult {
    /** The change of the labels, only for the items that exist. */
    change: LayoutItemLabelChange;
    /** The label, when the server answered it: for a label that it added or created. */
    label: { id: string; name: string } | null;
    /** The number of items whose labels changed. */
    changedCount: number;
    /** The items that do not exist any more, which the server did not change. */
    missingIds: string[];
    missingCount: number;
}

function toResult(
    labelId: string,
    hasLabel: boolean,
    layoutIds: string[],
    missingIds: string[],
): Pick<LayoutLabelChangeResult, 'change' | 'missingIds'> {
    return {
        change: { labelId, hasLabel, layoutIds: layoutIds.filter((layoutId) => !missingIds.includes(layoutId)) },
        missingIds,
    };
}

/**
 * Adds a label to the items, creates a label and adds it, or removes a label from them, and tells what changed. The
 * bulk actions of the table and the labels in the details change labels the same way.
 *
 * @private
 * @sw-package discovery
 */
export async function changeLayoutLabel(request: LayoutLabelRequest, layoutIds: string[]): Promise<LayoutLabelChangeResult> {
    const service = Shopware.Service('contentSystemLayoutLabelService');

    if (request.action === 'unassign') {
        const result = await service.unassign(request.labelId, layoutIds);

        return {
            ...toResult(request.labelId, false, layoutIds, result.notUnassignedLayoutIds),
            label: null,
            changedCount: result.unassigned,
            missingCount: result.notUnassigned,
        };
    }

    const result = await service.assign(
        request.action === 'assign' ? { layoutIds, labelId: request.labelId } : { layoutIds, label: request.label },
    );

    return {
        ...toResult(result.label.id, true, layoutIds, result.notAssignedLayoutIds),
        label: { id: result.label.id, name: result.label.name },
        changedCount: result.assigned,
        missingCount: result.notAssigned,
    };
}
