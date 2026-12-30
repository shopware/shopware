/**
 * @sw-package after-sales
 */

/**
 * Focuses the link of an item, or the fallback when the container does not show the item.
 *
 * @private
 */
export default function focusNewsItem(container: HTMLElement, id: string, fallback: HTMLElement): void {
    const link = container.querySelector<HTMLElement>(`[data-news-id="${id}"] a`);

    (link ?? fallback).focus();
}
