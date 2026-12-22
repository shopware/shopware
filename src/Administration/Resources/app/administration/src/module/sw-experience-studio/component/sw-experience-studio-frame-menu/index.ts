import type { PropType } from 'vue';
import type { TooltipPosition } from '../sw-experience-studio-canvas/canvas.config';
import template from './sw-experience-studio-frame-menu.html.twig';
import './sw-experience-studio-frame-menu.scss';

/**
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        label: {
            type: String,
            required: true,
        },
        /** A layout that was never saved has no saved state that a preview tab could show. */
        canOpenPreview: {
            type: Boolean,
            required: false,
            default: true,
        },
        /** The single editor has one preview, so it offers no second one. */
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

    emits: ['open-another', 'open-preview', 'translate'],

    data() {
        return {
            popoverClass: `experience-studio-frame-menu-${Shopware.Utils.createId()}-entity-results`,
        };
    },

    computed: {
        openPreviewTooltip(): string {
            return this.canOpenPreview
                ? this.$t('sw-experience-studio.detail.canvas.openPreviewInNewTab')
                : this.$t('sw-experience-studio.detail.canvas.openPreviewInNewTabUnsaved');
        },
    },

    methods: {
        focusTranslate(): void {
            (this.$refs.translate as { $el: HTMLElement } | undefined)?.$el.focus();
        },
    },
});
