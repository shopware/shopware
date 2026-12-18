import type { SegmentedControlActionsProp } from '@shopware-ag/meteor-component-library/dist/esm/MtSegmentedControl';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import template from './sw-experience-studio-overview-toolbar.html.twig';
import './sw-experience-studio-overview-toolbar.scss';
import type { LayoutOverviewDisplayMode } from '../../composables/use-layout-overview-display-mode';
import { LAYOUT_OVERVIEW_SORT_FIELDS } from '../../util/layout-overview.util';
import type {
    LayoutOverviewColumn,
    LayoutOverviewFilter,
    LayoutOverviewSort,
    LayoutOverviewSortDirection,
    LayoutOverviewSortField,
} from '../../util/layout-overview.util';
import {
    buildFilterFlags,
    buildFilterGroups,
    toggleFilterFlag,
    toggleFilterValue,
} from '../../util/layout-overview-filter.util';
import type {
    FilterFlag,
    FilterFlagOption,
    FilterGroup,
    FilterGroupKey,
    FilterKey,
} from '../../util/layout-overview-filter.util';
import type { LayoutOverviewFilterPill } from '../sw-experience-studio-overview-filter-pills';

/** What a menu item hands to its `select` listener: preventing the default keeps the menu open. */
type MenuSelectEvent = { preventDefault?: () => void } | undefined;

/** A pill with the filter that is left after its removal. */
type Pill = LayoutOverviewFilterPill & { remaining: LayoutOverviewFilter };

/**
 * The toolbar of the list of the Overview: the search, the Filter menu, the menu of the columns in the table, the
 * filters that are set as pills, and the buttons that reset the view or save it as a saved view. The grid gets a sort
 * order of its own, because it has no column heads, and a switch changes between grid and table.
 *
 * The toolbar shows the state it gets and emits each change of it, so the Overview keeps the state in its route.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        search: {
            type: String,
            required: true,
        },
        filter: {
            type: Object as PropType<LayoutOverviewFilter>,
            required: true,
        },
        /** The filters the list offers; a view of one kind, for example, has no filter for the kind. */
        offeredFilters: {
            type: Array as PropType<FilterKey[]>,
            required: true,
        },
        /** All labels, which the filter by label offers. */
        labels: {
            type: Array as PropType<ContentSystemLayoutLabel[]>,
            required: false,
            default: () => [],
        },
        /** The columns the table offers. */
        columns: {
            type: Array as PropType<LayoutOverviewColumn[]>,
            required: true,
        },
        /** The selected columns, also the ones the table does not offer at the moment. */
        selectedColumns: {
            type: Array as PropType<LayoutOverviewColumn[]>,
            required: true,
        },
        displayMode: {
            type: String as PropType<LayoutOverviewDisplayMode>,
            required: true,
        },
        sort: {
            type: Object as PropType<LayoutOverviewSort>,
            required: true,
        },
        /** Whether the merchant changed the filters, the sort order or the columns of the view. */
        isViewChanged: {
            type: Boolean,
            required: false,
            default: false,
        },
        allowSaveView: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    emits: {
        'update:search': (search: string) => typeof search === 'string',
        'update:filter': (filter: LayoutOverviewFilter) => typeof filter === 'object',
        'update:selectedColumns': (columns: LayoutOverviewColumn[]) => Array.isArray(columns),
        'update:displayMode': (displayMode: LayoutOverviewDisplayMode) => typeof displayMode === 'string',
        sort: (field: LayoutOverviewSortField, direction: LayoutOverviewSortDirection) =>
            typeof field === 'string' && typeof direction === 'string',
        reset: () => true,
        'save-view': () => true,
    },

    computed: {
        filterGroups(): FilterGroup[] {
            const labels = this.offeredFilters.includes('labels') ? this.labels : [];

            return buildFilterGroups(this.filter, (key) => this.$t(key), labels).filter((group) =>
                this.offeredFilters.includes(group.key),
            );
        },

        filterFlags(): FilterFlagOption[] {
            return buildFilterFlags(this.filter, (key) => this.$t(key)).filter((flag) =>
                this.offeredFilters.includes(flag.key),
            );
        },

        pills(): Pill[] {
            const values = this.filterGroups.flatMap((group) => {
                return group.options
                    .filter((option) => option.active)
                    .map((option) => ({
                        key: `${group.key}-${option.value}`,
                        label: option.label,
                        remaining: toggleFilterValue(this.filter, group.key, option.value),
                    }));
            });
            const flags = this.filterFlags
                .filter((flag) => flag.active)
                .map((flag) => ({
                    key: flag.key,
                    label: flag.label,
                    remaining: toggleFilterFlag(this.filter, flag.key),
                }));

            return [
                ...values,
                ...flags,
            ];
        },

        sortFieldOptions(): { value: LayoutOverviewSortField; label: string }[] {
            return LAYOUT_OVERVIEW_SORT_FIELDS.map((field) => ({
                value: field,
                label: this.$t(`sw-experience-studio.overview.sort.${field}`),
            }));
        },

        displayModeActions(): SegmentedControlActionsProp {
            return (['grid', 'table'] as LayoutOverviewDisplayMode[]).map((displayMode) => ({
                id: displayMode,
                iconName: displayMode === 'grid' ? 'regular-view-grid' : 'regular-list',
                isPressed: this.displayMode === displayMode,
                minSquare: true,
                onClick: () => {
                    if (displayMode !== this.displayMode) {
                        this.$emit('update:displayMode', displayMode);
                    }
                },
            }));
        },
    },

    methods: {
        /** A change of a filter keeps the Filter menu open, so the merchant can change more than one. */
        toggleValue(group: FilterGroupKey, value: string, event?: MenuSelectEvent): void {
            event?.preventDefault?.();

            this.$emit('update:filter', toggleFilterValue(this.filter, group, value));
        },

        toggleFlag(flag: FilterFlag, event?: MenuSelectEvent): void {
            event?.preventDefault?.();

            this.$emit('update:filter', toggleFilterFlag(this.filter, flag));
        },

        removePill(key: string): void {
            const pill = this.pills.find((entry) => entry.key === key);

            if (pill) {
                this.$emit('update:filter', pill.remaining);
            }
        },

        reverseSort(): void {
            this.$emit('sort', this.sort.field, this.sort.direction === 'asc' ? 'desc' : 'asc');
        },
    },
});
