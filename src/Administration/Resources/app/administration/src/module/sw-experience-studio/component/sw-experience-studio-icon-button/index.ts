import type { PropType } from 'vue';
import type { TooltipPosition } from '../sw-experience-studio-canvas/canvas.config';
import template from './sw-experience-studio-icon-button.html.twig';
import './sw-experience-studio-icon-button.scss';

/**
 * An icon button of the Experience Studio toolbars. It is not a Meteor button, because that has no pressed state
 * and a different look than these toolbars.
 * The label names the button for screen readers and explains it in a tooltip.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        icon: {
            type: String,
            required: true,
        },
        label: {
            type: String,
            required: true,
        },
        /** Whether a toggle is on; a plain action leaves it out. */
        pressed: {
            type: Boolean as PropType<boolean | null>,
            required: false,
            default: null,
        },
        disabled: {
            type: Boolean,
            required: false,
            default: false,
        },
        iconSize: {
            type: String as PropType<string | null>,
            required: false,
            default: null,
        },
        /** The side on which the tooltip opens. A button at the upper edge of the window has no room above it. */
        tooltipPosition: {
            type: String as PropType<TooltipPosition>,
            required: false,
            default: 'top',
        },
    },

    emits: ['click'],
});
