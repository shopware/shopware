import type { TooltipPosition, Viewport } from '../sw-experience-studio-canvas/canvas.config';
import template from './sw-experience-studio-frame-toolbar.html.twig';
import './sw-experience-studio-frame-toolbar.scss';

/**
 * The tools of one preview: undo and redo, the viewport, and the preview options in the frame menu. The canvas shows
 * them above its active frame, and the single editor above its one preview.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        viewport: {
            type: String as PropType<Viewport>,
            required: true,
        },
        /** The accessible name of the frame menu, which names the preview. */
        label: {
            type: String,
            required: true,
        },
        /** A layout that was never saved has no saved state that a preview tab could show. */
        canOpenPreview: {
            type: Boolean,
            default: true,
        },
        allowOpenAnother: {
            type: Boolean,
            default: true,
        },
        /** The side on which the tooltips open. Tools at the upper edge of the window have no room above them. */
        tooltipPosition: {
            type: String as PropType<TooltipPosition>,
            required: false,
            default: 'top',
        },
    },

    emits: [
        'viewport-change',
        'translate',
        'open-another',
        'open-preview',
    ],

    methods: {
        focusTranslate(): void {
            (this.$refs.frameMenu as { focusTranslate: () => void } | undefined)?.focusTranslate();
        },
    },
});
