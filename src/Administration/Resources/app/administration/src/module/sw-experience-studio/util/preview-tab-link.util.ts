import type { Router } from 'vue-router';

/**
 * The selections of a preview tab, as they are kept in its link.
 *
 * @private
 * @sw-package discovery
 */
export type PreviewTabSelection = {
    entityId?: string;
    languageId?: string;
    viewport?: string;
    salesChannelId?: string;
};

/**
 * Opens the preview of a layout in a new browser tab. The preview tab chooses every selection that is left out.
 * The new tab gets no reference to this one, so neither can change the other.
 *
 * @private
 * @sw-package discovery
 */
export function openPreviewTab(router: Pick<Router, 'resolve'>, layoutId: string, selection?: PreviewTabSelection): void {
    const { href } = router.resolve({
        name: 'sw.experience.studio.preview',
        params: { layoutId },
        query: selection,
    });

    window.open(href, '_blank', 'noopener');
}
