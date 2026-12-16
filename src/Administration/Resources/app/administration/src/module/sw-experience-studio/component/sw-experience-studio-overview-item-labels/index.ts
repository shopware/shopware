import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';
import type {
    ContentSystemLayoutLabel,
    ContentSystemLayoutLabelData,
} from 'src/core/service/api/content-system-layout-label.api.service';
import template from './sw-experience-studio-overview-item-labels.html.twig';
import './sw-experience-studio-overview-item-labels.scss';
import { changeLayoutLabel } from '../../util/layout-overview-label-change.util';
import type { LayoutLabelRequest } from '../../util/layout-overview-label-change.util';
import { getLabelsOfItem } from '../../util/layout-overview-label.util';

/**
 * The labels of one item in its details. A user who can change items adds and removes labels here, and can create a label
 * while adding it. When the server changed the labels of the item, the component emits `item-labels-changed` with the
 * change. After each change it emits `changed`, so the Overview loads the labels again, or `items-changed` with the id
 * of the item when the item does not exist any more, so the Overview loads its list again.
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
        /** All labels of the Overview. */
        labels: {
            type: Array as PropType<ContentSystemLayoutLabel[]>,
            required: true,
        },
        allowEdit: {
            type: Boolean,
            required: false,
            default: false,
        },
        /** The row of the details the labels are in. The menu opens below it, as wide as the row. */
        anchorElement: {
            type: Object as PropType<HTMLElement | null>,
            required: false,
            default: null,
        },
    },

    emits: [
        'item-labels-changed',
        'items-changed',
        'changed',
    ],

    data() {
        return {
            hasError: false,
        };
    },

    computed: {
        itemLabels(): ContentSystemLayoutLabel[] {
            return getLabelsOfItem(this.labels, this.item);
        },
    },

    methods: {
        assign(labelId: string, layoutIds: string[]): Promise<void> {
            return this.change({ action: 'assign', labelId }, layoutIds);
        },

        create(label: ContentSystemLayoutLabelData, layoutIds: string[]): Promise<void> {
            return this.change({ action: 'create', label }, layoutIds);
        },

        unassign(labelId: string, layoutIds: string[]): Promise<void> {
            return this.change({ action: 'unassign', labelId }, layoutIds);
        },

        async change(request: LayoutLabelRequest, layoutIds: string[]): Promise<void> {
            let missingIds: string[] = [];

            this.hasError = false;

            try {
                const result = await changeLayoutLabel(request, layoutIds);

                missingIds = result.missingIds;

                if (result.change.layoutIds.length > 0) {
                    this.$emit('item-labels-changed', result.change);
                }
            } catch {
                this.hasError = true;
            }

            // A different user may have deleted the item, or the label also when the change failed.
            if (missingIds.length > 0) {
                this.$emit('items-changed', missingIds);

                return;
            }

            this.$emit('changed');
        },
    },
});
