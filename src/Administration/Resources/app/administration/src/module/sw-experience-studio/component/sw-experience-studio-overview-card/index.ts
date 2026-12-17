import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';
import template from './sw-experience-studio-overview-card.html.twig';
import './sw-experience-studio-overview-card.scss';
import { describeItem, getTranslate } from '../../util/layout-overview-item.util';
import type { LayoutOverviewItemDescription } from '../../util/layout-overview-item.util';
import { getLabelsOfItem } from '../../util/layout-overview-label.util';

/**
 * One item of the Overview in the grid: the picture of the item, its name, whether it is a default, its kind, its
 * status, one more fact and its labels. A button with the name covers the whole card, and the card emits its `click`,
 * `dblclick` and `keydown`: the grid selects the item with a click, and opens it with a double click.
 *
 * With `allowCheck`, a checkbox at the top left corner checks the item for the actions on more than one item. The
 * slot `actions` takes the menu of the item, next to the name. The checkbox and the menu are above the button, so a
 * click on them does not select the item. Both show while the pointer is over the card or the focus is in it, and the
 * checkbox also while the item is checked.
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
        allowCheck: {
            type: Boolean,
            required: false,
            default: false,
        },
        checked: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    emits: {
        click: (event: MouseEvent) => event instanceof MouseEvent,
        dblclick: (event: MouseEvent) => event instanceof MouseEvent,
        keydown: (event: KeyboardEvent) => event instanceof KeyboardEvent,
        check: (checked: boolean) => typeof checked === 'boolean',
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
