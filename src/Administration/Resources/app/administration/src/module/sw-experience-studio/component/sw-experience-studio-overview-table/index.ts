import { ref } from 'vue';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';
import template from './sw-experience-studio-overview-table.html.twig';
import './sw-experience-studio-overview-table.scss';
import useLayoutOverviewItemCheck from '../../composables/use-layout-overview-item-check';
import useLayoutOverviewItemNavigation from '../../composables/use-layout-overview-item-navigation';
import type { LayoutOverviewColumn, LayoutOverviewSort, LayoutOverviewSortField } from '../../util/layout-overview.util';
import { getAriaSort, getColumnLabel, isSortableColumn } from '../../util/layout-overview-column.util';
import { describeItem, formatShortDate, getTranslate } from '../../util/layout-overview-item.util';
import type { LayoutOverviewItemDescription } from '../../util/layout-overview-item.util';
import { getLabelsOfItem } from '../../util/layout-overview-label.util';

type Item = ContentSystemLayoutOverviewItem;

interface Head {
    column: LayoutOverviewColumn;
    label: string;
    /** The field the column sorts by; `null` for a column the list cannot be sorted by. */
    sortField: LayoutOverviewSortField | null;
}

interface Row {
    item: Item;
    description: LayoutOverviewItemDescription;
    labels: ContentSystemLayoutLabel[];
    lastEdit: string;
    created: string;
    isSelected: boolean;
    isChecked: boolean;
}

/**
 * The items of the Overview as a table: the name, then the columns the merchant selected. A click on a column head
 * sorts by the column. A click on a name selects the item, a double click on a row opens it in the editor, and the
 * keyboard moves through the items, see `useLayoutOverviewItemNavigation`.
 *
 * With `allowCheck`, each row has a checkbox for the actions on more than one item, and the head one for all items of
 * the page, see `useLayoutOverviewItemCheck`. While items are checked, the slot `bulk-actions` covers the column heads
 * next to this checkbox. The slot is outside the cells of the table, so the column heads stay the headers of the cells
 * below them for screen readers; their sort buttons leave the tab order while the slot covers them. With `hasActions`,
 * each row ends with the slot `item-actions`, which stays at the right edge while the table scrolls sideways.
 *
 * The table is a design of the Experience Studio that the data table of Meteor does not offer yet.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        items: {
            type: Array as PropType<Item[]>,
            required: true,
        },
        /** The columns after the name, which the table always shows. */
        columns: {
            type: Array as PropType<LayoutOverviewColumn[]>,
            required: true,
        },
        sort: {
            type: Object as PropType<LayoutOverviewSort>,
            required: true,
        },
        labels: {
            type: Array as PropType<ContentSystemLayoutLabel[]>,
            required: false,
            default: () => [],
        },
        /** The selected item, whose details are open. */
        selectedId: {
            type: String as PropType<string | null>,
            required: false,
            default: null,
        },
        /** The checked items, also the ones of other pages. */
        checkedIds: {
            type: Array as PropType<string[]>,
            required: false,
            default: () => [],
        },
        allowCheck: {
            type: Boolean,
            required: false,
            default: false,
        },
        hasActions: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    emits: {
        /** An item was selected; with `focusDetails`, the keyboard selected it and the focus goes to its details. */
        select: (item: Item, focusDetails: boolean) => typeof item === 'object' && typeof focusDetails === 'boolean',
        open: (item: Item) => typeof item === 'object',
        'close-details': () => true,
        sort: (field: LayoutOverviewSortField) => typeof field === 'string',
        check: (item: Item, checked: boolean) => typeof item === 'object' && typeof checked === 'boolean',
        /** All items of the page get checked, or unchecked when all of them are checked. */
        'check-page': (checked: boolean) => typeof checked === 'boolean',
    },

    setup(props, { emit }) {
        const root = ref<HTMLElement | null>(null);

        return {
            root,
            ...useLayoutOverviewItemNavigation({
                items: () => props.items,
                hasSelection: () => props.selectedId !== null,
                root,
                onSelect: (item, focusDetails) => emit('select', item, focusDetails),
                onOpen: (item) => emit('open', item),
                onCloseDetails: () => emit('close-details'),
            }),
            ...useLayoutOverviewItemCheck({
                items: () => props.items,
                checkedIds: () => props.checkedIds,
                allowCheck: () => props.allowCheck,
                root,
                onCheck: (item, checked) => emit('check', item, checked),
                onCheckPage: (checked) => emit('check-page', checked),
            }),
        };
    },

    computed: {
        /** The sort buttons under the actions for the checked items are no stop of the tab order. */
        sortTabindex(): number | undefined {
            return this.isChecking ? -1 : undefined;
        },

        heads(): Head[] {
            return this.columns.map((column) => ({
                column,
                label: getColumnLabel((key) => this.$t(key), column),
                sortField: isSortableColumn(column) ? column : null,
            }));
        },

        rows(): Row[] {
            const translate = getTranslate(this);

            return this.items.map((item) => ({
                item,
                description: describeItem(translate, item),
                labels: getLabelsOfItem(this.labels, item),
                lastEdit: formatShortDate(item.lastEditedAt),
                created: formatShortDate(item.createdAt),
                isSelected: item.id === this.selectedId,
                isChecked: this.isChecked(item.id),
            }));
        },
    },

    methods: {
        getAriaSort(field: LayoutOverviewSortField): 'ascending' | 'descending' | 'none' {
            return getAriaSort(this.sort, field);
        },

        getSortIcon(field: LayoutOverviewSortField): string | null {
            if (this.sort.field !== field) {
                return null;
            }

            return this.sort.direction === 'asc' ? 'regular-chevron-up-xxs' : 'regular-chevron-down-xxs';
        },
    },
});
