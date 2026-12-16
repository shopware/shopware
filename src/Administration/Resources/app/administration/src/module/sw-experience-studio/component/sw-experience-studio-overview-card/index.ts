import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';
import template from './sw-experience-studio-overview-card.html.twig';
import './sw-experience-studio-overview-card.scss';
import { describeItem, getTranslate } from '../../util/layout-overview-item.util';
import type { LayoutOverviewItemDescription } from '../../util/layout-overview-item.util';
import { getLabelsOfItem } from '../../util/layout-overview-label.util';

/**
 * One item of the Overview in the grid: a button with the picture of the item, its name, whether it is a default, its
 * kind, its status, one more fact and its labels. The grid listens to the button: a click selects the item, a double
 * click opens it.
 *
 * The card is a design of the Experience Studio that Meteor has no component for yet.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        item: {
            type: Object as PropType<ContentSystemLayoutOverviewItem>,
            required: true,
        },
        /** All labels; the card shows the ones of the item. */
        labels: {
            type: Array as PropType<ContentSystemLayoutLabel[]>,
            required: false,
            default: () => [],
        },
        selected: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    computed: {
        description(): LayoutOverviewItemDescription {
            return describeItem(getTranslate(this), this.item);
        },

        itemLabels(): ContentSystemLayoutLabel[] {
            return getLabelsOfItem(this.labels, this.item);
        },
    },
});
