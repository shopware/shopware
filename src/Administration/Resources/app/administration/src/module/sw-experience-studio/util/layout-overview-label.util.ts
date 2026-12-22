import { CONTENT_SYSTEM_LAYOUT_LABEL_COLORS } from 'src/core/service/api/content-system-layout-label.api.service';
import type {
    ContentSystemLayoutLabel,
    ContentSystemLayoutLabelColor,
} from 'src/core/service/api/content-system-layout-label.api.service';

/**
 * How many of the selected items have a label.
 *
 * @private
 * @sw-package discovery
 */
export type LayoutLabelSelectionState = 'all' | 'some' | 'none';

/**
 * An item of the Overview with the ids of its labels.
 *
 * @private
 * @sw-package discovery
 */
export type LayoutLabelledItem = { id: string; labelIds: string[] };

/**
 * The server added a label to the items or removed it from them.
 *
 * @private
 * @sw-package discovery
 */
export interface LayoutItemLabelChange {
    labelId: string;
    layoutIds: string[];
    hasLabel: boolean;
}

/**
 * The colour of a new label when each colour is in use already.
 */
const FALLBACK_COLOR: ContentSystemLayoutLabelColor = 'teal';

/**
 * The colours of the colour picker, in its order.
 *
 * @private
 * @sw-package discovery
 */
export const LAYOUT_LABEL_COLORS: readonly ContentSystemLayoutLabelColor[] = CONTENT_SYSTEM_LAYOUT_LABEL_COLORS;

/**
 * Tells whether the value is a colour of the palette, for example before it becomes a CSS class.
 *
 * @private
 * @sw-package discovery
 */
export function isLayoutLabelColor(color: unknown): color is ContentSystemLayoutLabelColor {
    return LAYOUT_LABEL_COLORS.includes(color as ContentSystemLayoutLabelColor);
}

/**
 * The labels that the item has, in the order of the list of labels.
 *
 * @private
 * @sw-package discovery
 */
export function getLabelsOfItem(labels: ContentSystemLayoutLabel[], item: LayoutLabelledItem): ContentSystemLayoutLabel[] {
    return labels.filter((label) => item.labelIds.includes(label.id));
}

/**
 * The item with the change of its labels, or the item itself when the change is for other items.
 *
 * @private
 * @sw-package discovery
 */
export function applyItemLabelChange<T extends LayoutLabelledItem>(item: T, change: LayoutItemLabelChange): T {
    if (!change.layoutIds.includes(item.id)) {
        return item;
    }

    const labelIds = item.labelIds.filter((labelId) => labelId !== change.labelId);

    return { ...item, labelIds: change.hasLabel ? [...labelIds, change.labelId] : labelIds };
}

/**
 * The label that has the name. As for the server, the spaces around the name do not matter, but its case and its
 * accents do: "Sale", "sale" and "Säle" are three labels.
 *
 * @private
 * @sw-package discovery
 */
export function findLabelByName(labels: ContentSystemLayoutLabel[], name: string): ContentSystemLayoutLabel | undefined {
    const wanted = name.trim();

    return wanted === '' ? undefined : labels.find((label) => label.name.trim() === wanted);
}

/**
 * The labels whose name contains the term, for the search of the label menu. Without a term these are all labels.
 *
 * @private
 * @sw-package discovery
 */
export function searchLabels(labels: ContentSystemLayoutLabel[], term: string): ContentSystemLayoutLabel[] {
    const wanted = term.trim().toLowerCase();

    return labels.filter((label) => label.name.toLowerCase().includes(wanted));
}

/**
 * The colour of a new label: the first colour that no label has. Grey is never the suggestion, because a grey label
 * looks like a status.
 *
 * @private
 * @sw-package discovery
 */
export function getNextLabelColor(labels: { color: string }[]): ContentSystemLayoutLabelColor {
    const used = new Set(labels.map((label) => label.color));

    return LAYOUT_LABEL_COLORS.find((color) => color !== 'grey' && !used.has(color)) ?? FALLBACK_COLOR;
}

/**
 * Tells whether all, some or none of the selected items have the label.
 *
 * @private
 * @sw-package discovery
 */
export function getLabelSelectionState(
    label: ContentSystemLayoutLabel,
    items: LayoutLabelledItem[],
): LayoutLabelSelectionState {
    const labelled = items.filter((item) => item.labelIds.includes(label.id)).length;

    if (labelled === 0) {
        return 'none';
    }

    return labelled === items.length ? 'all' : 'some';
}

/**
 * The ids of a label filter without the labels that do not exist any more, for example after the delete of a label.
 *
 * @private
 * @sw-package discovery
 */
export function removeUnknownLabelIds(labelIds: string[], labels: ContentSystemLayoutLabel[]): string[] {
    return labelIds.filter((labelId) => labels.some((label) => label.id === labelId));
}
