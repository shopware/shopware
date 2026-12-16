import type { PropType } from 'vue';
import template from './sw-experience-studio-icon-button.html.twig';
import './sw-experience-studio-icon-button.scss';

/**
 * An icon button of the Experience Studio toolbars, for toolbars where the Meteor buttons are too large.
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
    },

    emits: ['click'],
});
