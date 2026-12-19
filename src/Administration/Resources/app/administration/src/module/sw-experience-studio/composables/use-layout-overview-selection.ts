import { computed, ref } from 'vue';
import type { ComputedRef, Ref } from 'vue';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';

type Item = ContentSystemLayoutOverviewItem;

/**
 * The most items the merchant can select. The server changes at most this many items in one request too.
 *
 * @private
 * @sw-package discovery
 */
export const LAYOUT_OVERVIEW_SELECTION_LIMIT = 500;

/**
 * @private
 * @sw-package discovery
 */
export interface UseLayoutOverviewSelectionReturn {
    /** The selected items in the order the merchant selected them, also the ones of other pages. */
    checkedItems: Ref<Item[]>;
    checkedIds: ComputedRef<string[]>;
    /**
     * Selects the item, or removes it from the selection. Tells whether the selection is as asked: `false` when the
     * selection has the most items already, so the item stays unselected.
     */
    setChecked: (item: Item, checked: boolean) => boolean;
    /**
     * Selects all given items, or removes them from the selection; the other selected items stay. The given items that
     * are not selected yet join in their order until the selection has the most items. Tells whether all given items
     * are selected.
     */
    setAllChecked: (items: Item[], checked: boolean) => boolean;
    clearChecked: () => void;
    /** Removes the items from the selection, for example after they were deleted. */
    removeChecked: (itemIds: string[]) => void;
    /** Changes the selected items, for example to the values of a page that was loaded again. */
    updateChecked: (update: (item: Item) => Item) => void;
}

/**
 * The items that the merchant selected in the table for the actions on more than one item. The selection stays when
 * the search, a filter or the page hides a selected item; the Overview clears it for a different list. It has at most
 * `LAYOUT_OVERVIEW_SELECTION_LIMIT` items.
 *
 * @private
 * @sw-package discovery
 */
export default function useLayoutOverviewSelection(): UseLayoutOverviewSelectionReturn {
    const checkedItems = ref<Item[]>([]);

    return {
        checkedItems,

        checkedIds: computed(() => checkedItems.value.map((item) => item.id)),

        setChecked(item: Item, checked: boolean): boolean {
            const others = checkedItems.value.filter((entry) => entry.id !== item.id);
            const isSelected = others.length < checkedItems.value.length;

            if (checked && !isSelected && others.length >= LAYOUT_OVERVIEW_SELECTION_LIMIT) {
                return false;
            }

            checkedItems.value = checked ? [...others, item] : others;

            return true;
        },

        setAllChecked(items: Item[], checked: boolean): boolean {
            const ids = items.map((item) => item.id);
            const others = checkedItems.value.filter((item) => !ids.includes(item.id));

            if (!checked) {
                checkedItems.value = others;

                return true;
            }

            // The given items that are selected already stay; the others fill the room that is left.
            const selectedIds = checkedItems.value.map((item) => item.id);
            let room = LAYOUT_OVERVIEW_SELECTION_LIMIT - checkedItems.value.length;
            const kept: Item[] = [];

            items.forEach((item) => {
                if (selectedIds.includes(item.id)) {
                    kept.push(item);
                } else if (room > 0) {
                    kept.push(item);
                    room -= 1;
                }
            });

            checkedItems.value = [...others, ...kept];

            return kept.length === items.length;
        },

        clearChecked(): void {
            checkedItems.value = [];
        },

        removeChecked(itemIds: string[]): void {
            checkedItems.value = checkedItems.value.filter((item) => !itemIds.includes(item.id));
        },

        updateChecked(update: (item: Item) => Item): void {
            checkedItems.value = checkedItems.value.map(update);
        },
    };
}
