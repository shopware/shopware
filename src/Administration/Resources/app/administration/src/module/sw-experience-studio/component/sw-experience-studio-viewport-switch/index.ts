import type { PropType } from 'vue';
import {
    VIEWPORT_ICONS,
    VIEWPORT_LABELS,
    VIEWPORT_PRESETS,
    type TooltipPosition,
    type Viewport,
    type ViewportPreset,
} from '../sw-experience-studio-canvas/canvas.config';
import template from './sw-experience-studio-viewport-switch.html.twig';
import './sw-experience-studio-viewport-switch.scss';

/**
 * Switches a preview between the mobile, tablet and desktop viewports.
 * A preview resized by hand shows that its viewport is custom.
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
        disabled: {
            type: Boolean,
            required: false,
            default: false,
        },
        /** The side on which the tooltips open. Tools at the upper edge of the window have no room above them. */
        tooltipPosition: {
            type: String as PropType<TooltipPosition>,
            required: false,
            default: 'top',
        },
    },

    emits: ['change'],

    computed: {
        options(): Array<{ value: ViewportPreset; label: string; icon: string }> {
            return VIEWPORT_PRESETS.map((value) => ({
                value,
                label: this.$t(VIEWPORT_LABELS[value]),
                icon: VIEWPORT_ICONS[value],
            }));
        },
    },
});
