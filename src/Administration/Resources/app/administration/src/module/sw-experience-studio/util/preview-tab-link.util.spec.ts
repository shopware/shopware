import type { Router } from 'vue-router';
import { openPreviewTab } from './preview-tab-link.util';

/**
 * @sw-package discovery
 */

function createRouter() {
    return {
        resolve: jest.fn((location: { params: { layoutId: string }; query?: Record<string, string> }) => ({
            href: `#/preview/${location.params.layoutId}?${new URLSearchParams(location.query).toString()}`,
        })),
    };
}

describe('module/sw-experience-studio/util/preview-tab-link.util', () => {
    let open: jest.SpyInstance;

    beforeEach(() => {
        open = jest.spyOn(window, 'open').mockImplementation(() => null);
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    /** @characterization */
    it('opens the preview of the layout with the selections in a new browser tab without a reference to this one', () => {
        const router = createRouter();

        openPreviewTab(router as unknown as Router, 'summer-sale', { entityId: 'summer-shoes', languageId: 'deutsch' });

        expect(router.resolve).toHaveBeenCalledWith({
            name: 'sw.experience.studio.preview',
            params: { layoutId: 'summer-sale' },
            query: { entityId: 'summer-shoes', languageId: 'deutsch' },
        });
        expect(open).toHaveBeenCalledTimes(1);
        expect(open).toHaveBeenCalledWith(
            '#/preview/summer-sale?entityId=summer-shoes&languageId=deutsch',
            '_blank',
            'noopener',
        );
    });

    /** @characterization */
    it('leaves every selection to the preview tab when none is given', () => {
        const router = createRouter();

        openPreviewTab(router as unknown as Router, 'summer-sale');

        expect(router.resolve).toHaveBeenCalledWith({
            name: 'sw.experience.studio.preview',
            params: { layoutId: 'summer-sale' },
        });
        expect(open).toHaveBeenCalledWith('#/preview/summer-sale?', '_blank', 'noopener');
    });
});
