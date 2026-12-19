import type { ContentSystemLayoutLabelColor } from 'src/core/service/api/content-system-layout-label.api.service';
import { isLayoutLabelColor } from '../../util/layout-overview-label.util';
import template from './sw-experience-studio-overview-label-chip.html.twig';
import './sw-experience-studio-overview-label-chip.scss';

/**
 * A label of the Overview: its name on a tint of its colour. With `dot` it shows only the colour, next to a name that
 * the parent renders. The badge of Meteor is not used, because its variants mean states.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        name: {
            type: String,
            required: false,
            default: '',
        },
        color: {
            type: String as PropType<ContentSystemLayoutLabelColor>,
            required: true,
        },
        dot: {
            type: Boolean,
            required: false,
            default: false,
        },
        size: {
            type: String as PropType<'s' | 'm'>,
            required: false,
            default: 's',
        },
    },

    computed: {
        // A colour that the palette does not have shows as grey.
        colorClass(): string {
            return `is--${isLayoutLabelColor(this.color) ? this.color : 'grey'}`;
        },
    },
});
