import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';
import template from './sw-experience-studio-overview-details.html.twig';
import './sw-experience-studio-overview-details.scss';
import { describeItem, formatDate, getTranslate } from '../../util/layout-overview-item.util';
import type { LayoutOverviewItemDescription } from '../../util/layout-overview-item.util';
import type { LayoutItemLabelChange } from '../../util/layout-overview-label.util';

type Item = ContentSystemLayoutOverviewItem;

/** The double-click time of Windows by default, which is the longest of the common systems. */
const DOUBLE_CLICK_TIME = 500;

/**
 * The details of the selected item of the Overview, next to the list: its name, kind and status, the buttons that
 * open it in the editor and in the preview, what uses it, whether it is a default, its labels and workspaces, and when it was edited and
 * created. A template gets the rows to change its default and its assignments, and the merchant with the editor role
 * changes its labels here. The details name the assigned products or categories only with `allowAssign`; without it,
 * they show only their number.
 *
 * The slot `actions` takes the menu of the item, next to the close button in the header.
 *
 * Escape and the close button close the details. The Overview puts the focus on the heading with `focusHeading()`
 * when the keyboard selected the item, so a screen reader tells which details the focus is in.
 *
 * The details lie over the list. The first click of a double click on an item opens them, so they can cover the item
 * before the second click. For the double-click time after they open, they let clicks through to the list, so the
 * double click still opens the item in the editor.
 *
 * The details are a side panel of the Experience Studio that Meteor has no component for yet.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        item: {
            type: Object as PropType<Item>,
            required: true,
        },
        labels: {
            type: Array as PropType<ContentSystemLayoutLabel[]>,
            required: false,
            default: () => [],
        },
        allowEdit: {
            type: Boolean,
            required: false,
            default: false,
        },
        /** Whether the merchant may make a template the default, which is a system setting. */
        allowChangeDefault: {
            type: Boolean,
            required: false,
            default: false,
        },
        /** Whether the merchant may view and change the products or categories assigned to a template. */
        allowAssign: {
            type: Boolean,
            required: false,
            default: false,
        },
        /** The workspace whose list the Overview shows, which gets no workspace note. */
        activeWorkspaceId: {
            type: String as PropType<string | null>,
            required: false,
            default: null,
        },
    },

    emits: {
        close: () => true,
        open: (item: Item) => typeof item === 'object',
        preview: (item: Item) => typeof item === 'object',
        /** The default or the assignments of the item changed. */
        changed: () => true,
        'item-labels-changed': (change: LayoutItemLabelChange) => typeof change === 'object',
        /** Items changed; the ones in `missingIds` do not exist any more. */
        'items-changed': (missingIds?: string[]) => missingIds === undefined || Array.isArray(missingIds),
        'labels-changed': () => true,
        'open-workspace': (workspaceId: string) => typeof workspaceId === 'string',
    },

    data() {
        return {
            /** The row with the labels of the item, below which the label menu opens. */
            labelsRowElement: null as HTMLElement | null,
            /** Whether the details just opened and let clicks through to the list. */
            isOpening: true,
            openingTimer: null as ReturnType<typeof setTimeout> | null,
        };
    },

    mounted(): void {
        this.openingTimer = setTimeout(() => {
            this.isOpening = false;
        }, DOUBLE_CLICK_TIME);
    },

    beforeUnmount(): void {
        if (this.openingTimer !== null) {
            clearTimeout(this.openingTimer);
        }
    },

    computed: {
        description(): LayoutOverviewItemDescription {
            return describeItem(getTranslate(this), this.item);
        },

        /** Only a template has a default and assignments. */
        isTemplate(): boolean {
            return this.item.kind === 'product' || this.item.kind === 'category';
        },

        lastEdit(): string {
            return formatDate(this.item.lastEditedAt);
        },

        created(): string {
            return formatDate(this.item.createdAt);
        },
    },

    methods: {
        focusHeading(): void {
            (this.$el as HTMLElement).querySelector<HTMLElement>('.sw-experience-studio-overview-details__name')?.focus();
        },

        /** Keeps the row of the labels, or `null` while the details do not show it. */
        setLabelsRowElement(element: unknown): void {
            this.labelsRowElement = element instanceof HTMLElement ? element : null;
        },
    },
});
