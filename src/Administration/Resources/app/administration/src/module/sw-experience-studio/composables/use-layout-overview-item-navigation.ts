import type { Ref } from 'vue';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';

type Item = ContentSystemLayoutOverviewItem;

/**
 * @private
 * @sw-package discovery
 */
export interface UseLayoutOverviewItemNavigationOptions {
    /** The items in the order of the list. */
    items: () => Item[];
    /** Whether the details of an item are open. */
    hasSelection: () => boolean;
    /** The element of the list, which has the items, each with its id in `data-item-id`. */
    root: Ref<HTMLElement | null>;
    /** Selects an item; with `focusDetails` the focus moves to its details. */
    onSelect: (item: Item, focusDetails: boolean) => void;
    onOpen: (item: Item) => void;
    onCloseDetails: () => void;
}

/**
 * @private
 * @sw-package discovery
 */
export interface UseLayoutOverviewItemNavigationReturn {
    onItemClick: (event: MouseEvent, item: Item) => void;
    onItemKeydown: (event: KeyboardEvent, item: Item) => void;
    focusItem: (itemId: string) => void;
}

const STEPS: Record<string, number> = { ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1 };

/**
 * How the merchant moves through the items of a list of the Overview with the keyboard, in the grid and in the table.
 * The arrow keys select the next or the previous item and keep the focus in the list. Enter or Space on an item
 * selects it and puts the focus on its details, so the merchant reaches them without tabbing through the rest of the
 * list; a click with the mouse keeps the focus on the item. Ctrl or Cmd with Enter opens the item in the editor, and
 * Escape closes the details.
 *
 * @private
 * @sw-package discovery
 */
export default function useLayoutOverviewItemNavigation({
    items,
    hasSelection,
    root,
    onSelect,
    onOpen,
    onCloseDetails,
}: UseLayoutOverviewItemNavigationOptions): UseLayoutOverviewItemNavigationReturn {
    function focusItem(itemId: string): void {
        root.value?.querySelector<HTMLElement>(`[data-item-id="${itemId}"]`)?.focus();
    }

    return {
        focusItem,

        // A click that the keyboard triggers counts no clicks.
        onItemClick(event: MouseEvent, item: Item): void {
            onSelect(item, event.detail === 0);
        },

        onItemKeydown(event: KeyboardEvent, item: Item): void {
            if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
                event.preventDefault();
                onOpen(item);

                return;
            }

            if (event.key === 'Escape' && hasSelection()) {
                event.preventDefault();
                onCloseDetails();

                return;
            }

            const step = STEPS[event.key];

            if (step === undefined) {
                return;
            }

            const list = items();
            const next = list[list.findIndex((entry) => entry.id === item.id) + step];

            if (!next) {
                return;
            }

            event.preventDefault();
            onSelect(next, false);
            focusItem(next.id);
        },
    };
}
