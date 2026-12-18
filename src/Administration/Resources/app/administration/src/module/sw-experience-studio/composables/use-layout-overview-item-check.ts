import { computed, nextTick } from 'vue';
import type { ComputedRef, Ref } from 'vue';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';

type Item = ContentSystemLayoutOverviewItem;

/**
 * @private
 * @sw-package discovery
 */
export interface UseLayoutOverviewItemCheckOptions {
    /** The items of the page in the order of the list. */
    items: () => Item[];
    /** The checked items, also the ones of other pages. */
    checkedIds: () => string[];
    /** Whether the items have checkboxes. */
    allowCheck: () => boolean;
    /**
     * The element of the list. The checkbox of each item has its id in `data-check-item`, and the checkbox of the
     * page has `data-check-page`.
     */
    root: Ref<HTMLElement | null>;
    onCheck: (item: Item, checked: boolean) => void;
    /** All items of the page get checked, or unchecked when all of them are checked. */
    onCheckPage: (checked: boolean) => void;
}

/**
 * @private
 * @sw-package discovery
 */
export interface UseLayoutOverviewItemCheckReturn {
    /** While items are checked, the list shows the actions for them. */
    isChecking: ComputedRef<boolean>;
    isPageChecked: ComputedRef<boolean>;
    isPagePartlyChecked: ComputedRef<boolean>;
    isChecked: (itemId: string) => boolean;
    onCheck: (item: Item, checked: boolean) => void;
    onCheckPage: () => void;
}

/** The input of a checkbox, which is the element itself or inside it. */
function getCheckboxInput(element: Element | null): HTMLInputElement | null {
    if (element instanceof HTMLInputElement) {
        return element;
    }

    return element?.querySelector<HTMLInputElement>('input[type="checkbox"]') ?? null;
}

/**
 * How the merchant checks items of a list of the Overview for the actions on more than one item, in the grid and in
 * the table: one checkbox for each item, and one for all items of the page.
 *
 * @private
 * @sw-package discovery
 */
export default function useLayoutOverviewItemCheck({
    items,
    checkedIds,
    allowCheck,
    root,
    onCheck,
    onCheckPage,
}: UseLayoutOverviewItemCheckOptions): UseLayoutOverviewItemCheckReturn {
    const isChecking = computed(() => allowCheck() && checkedIds().length > 0);
    const checkedCountOfPage = computed(() => items().filter((item) => checkedIds().includes(item.id)).length);
    const isPageChecked = computed(() => items().length > 0 && checkedCountOfPage.value === items().length);
    const isPagePartlyChecked = computed(() => checkedCountOfPage.value > 0 && checkedCountOfPage.value < items().length);

    /**
     * A checkbox shows what the merchant clicked, also when the Overview does not check the item, for example
     * because the most items are checked already. Its state stays the same then, so Vue does not change the
     * checkbox: after the Overview handled the click, each checkbox shows whether its items are checked again.
     */
    async function showCheckedItems(): Promise<void> {
        await nextTick();
        const element = root.value;
        if (element === null) {
            return;
        }

        element.querySelectorAll<HTMLElement>('[data-check-item]').forEach((checkbox) => {
            const input = getCheckboxInput(checkbox);
            if (input !== null) {
                input.checked = checkedIds().includes(checkbox.dataset.checkItem ?? '');
            }
        });

        const pageInput = getCheckboxInput(element.querySelector('[data-check-page]'));
        if (pageInput !== null) {
            pageInput.checked = isPageChecked.value;
            pageInput.indeterminate = isPagePartlyChecked.value;
        }
    }

    return {
        isChecking,
        isPageChecked,
        isPagePartlyChecked,
        isChecked: (itemId) => checkedIds().includes(itemId),
        onCheck(item, checked): void {
            onCheck(item, checked);
            void showCheckedItems();
        },
        onCheckPage(): void {
            onCheckPage(!isPageChecked.value);
            void showCheckedItems();
        },
    };
}
