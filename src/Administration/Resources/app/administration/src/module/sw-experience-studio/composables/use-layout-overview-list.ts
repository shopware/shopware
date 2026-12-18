import { computed } from 'vue';
import type { ComputedRef, Ref } from 'vue';
import type { LocationQuery } from 'vue-router';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import type { ContentSystemLayoutOverviewSavedView } from 'src/core/service/api/content-system-layout-overview-view.api.service';
import type {
    ContentSystemLayoutOverviewKind,
    ContentSystemLayoutOverviewRequest,
    ContentSystemLayoutOverviewWorkspace,
} from 'src/core/service/api/content-system-layout-overview.api.service';
import {
    LAYOUT_OVERVIEW_COLUMNS,
    getAvailableViews,
    getDefaultSort,
    isFilterActive,
    isLayoutOverviewSortField,
    isLayoutOverviewView,
    parseColumns,
    parseFilter,
} from '../util/layout-overview.util';
import type {
    LayoutOverviewColumn,
    LayoutOverviewFilter,
    LayoutOverviewSort,
    LayoutOverviewView,
} from '../util/layout-overview.util';
import type { FilterKey } from '../util/layout-overview-filter.util';
import { removeUnknownLabelIds } from '../util/layout-overview-label.util';
import { parsePagination } from '../util/layout-overview-pagination.util';
import type { LayoutOverviewPagination } from '../util/layout-overview-pagination.util';
import { getOverviewRequest, getOverviewRequestKey } from '../util/layout-overview-request.util';
import { getSavedViewStateFromQuery, isQueryDifferentFromSavedViewState } from '../util/layout-overview-saved-view.util';
import type { LayoutOverviewSavedViewState } from '../util/layout-overview-saved-view.util';

/**
 * What the list depends on besides the query of the route: what the Overview loaded.
 *
 * @private
 * @sw-package discovery
 */
export interface UseLayoutOverviewListOptions {
    query: Ref<LocationQuery>;
    viewCounts: Ref<Record<LayoutOverviewView, number>>;
    isLoading: Ref<boolean>;
    workspaces: Ref<ContentSystemLayoutOverviewWorkspace[]>;
    labels: Ref<ContentSystemLayoutLabel[]>;
    hasLoadedLabels: Ref<boolean>;
    savedViews: Ref<ContentSystemLayoutOverviewSavedView[]>;
}

/**
 * @private
 * @sw-package discovery
 */
export interface UseLayoutOverviewListReturn {
    view: ComputedRef<LayoutOverviewView>;
    activeWorkspace: ComputedRef<ContentSystemLayoutOverviewWorkspace | null>;
    activeLabel: ComputedRef<ContentSystemLayoutLabel | null>;
    activeSavedView: ComputedRef<ContentSystemLayoutOverviewSavedView | null>;
    markedView: ComputedRef<LayoutOverviewView | null>;
    search: ComputedRef<string>;
    sort: ComputedRef<LayoutOverviewSort>;
    pagination: ComputedRef<LayoutOverviewPagination>;
    selectedId: ComputedRef<string>;
    filterLabelIds: ComputedRef<string[]>;
    filter: ComputedRef<LayoutOverviewFilter>;
    hasFilter: ComputedRef<boolean>;
    offeredFilters: ComputedRef<FilterKey[]>;
    createKind: ComputedRef<ContentSystemLayoutOverviewKind | null>;
    offersWorkspaceFilter: ComputedRef<boolean>;
    selectedColumns: ComputedRef<LayoutOverviewColumn[]>;
    offeredColumns: ComputedRef<LayoutOverviewColumn[]>;
    tableColumns: ComputedRef<LayoutOverviewColumn[]>;
    isViewChanged: ComputedRef<boolean>;
    isFilterChanged: ComputedRef<boolean>;
    savedViewState: ComputedRef<LayoutOverviewSavedViewState>;
    request: ComputedRef<ContentSystemLayoutOverviewRequest>;
    requestKey: ComputedRef<string>;
    listKey: ComputedRef<string>;
}

function queryValue(query: LocationQuery, key: string): string {
    const value = query[key];

    return typeof value === 'string' ? value : '';
}

type ListSource = Pick<
    UseLayoutOverviewListReturn,
    'view' | 'activeWorkspace' | 'activeLabel' | 'activeSavedView' | 'markedView' | 'createKind' | 'offersWorkspaceFilter'
>;

type ListFilter = Pick<UseLayoutOverviewListReturn, 'filterLabelIds' | 'filter' | 'hasFilter' | 'offeredFilters'>;

/**
 * Which list the route names: a view, or the list of a workspace, of a label or of a saved view.
 */
function useListSource({
    query,
    viewCounts,
    isLoading,
    workspaces,
    labels,
    savedViews,
}: UseLayoutOverviewListOptions): ListSource {
    const view = computed<LayoutOverviewView>(() => {
        const value = queryValue(query.value, 'view');

        // The list of a workspace or of a label is no view of a kind: it has the items of all kinds.
        if (
            !isLayoutOverviewView(value) ||
            queryValue(query.value, 'workspace') !== '' ||
            queryValue(query.value, 'label') !== ''
        ) {
            return 'all';
        }

        // Until the items are loaded, the view of the route stays: a reload must not fall back to All. Then the route
        // names All too. A saved view keeps its view: based on Unused, it lists nothing while no item is unused,
        // instead of all items under its own name.
        if (isLoading.value || queryValue(query.value, 'savedView') !== '') {
            return value;
        }

        return getAvailableViews(viewCounts.value).includes(value) ? value : 'all';
    });

    const activeWorkspace = computed(() => {
        const workspaceId = queryValue(query.value, 'workspace');

        return workspaces.value.find((workspace) => workspace.id === workspaceId) ?? null;
    });

    const activeLabel = computed(() => {
        const labelId = queryValue(query.value, 'label');

        return labels.value.find((label) => label.id === labelId) ?? null;
    });

    const activeSavedView = computed(() => {
        const viewId = queryValue(query.value, 'savedView');

        return savedViews.value.find((savedView) => savedView.id === viewId) ?? null;
    });

    return {
        view,
        activeWorkspace,
        activeLabel,
        activeSavedView,

        // The view the left panel marks: none while the list is the one of a workspace, of a label or of a saved view.
        markedView: computed(() => {
            const isOtherList = activeWorkspace.value ?? activeLabel.value ?? activeSavedView.value;

            return isOtherList === null ? view.value : null;
        }),

        // The kind of a new item: the one of the current view, or none when the merchant has to select it.
        createKind: computed(() => (view.value === 'all' || view.value === 'unused' ? null : view.value)),

        // The filter and the column for workspaces need a workspace, and the list of a workspace needs neither.
        offersWorkspaceFilter: computed(() => workspaces.value.length > 0 && activeWorkspace.value === null),
    };
}

/**
 * The filters of the route that the list offers and applies.
 */
function useListFilter(
    { query, labels, hasLoadedLabels }: UseLayoutOverviewListOptions,
    { view, activeWorkspace, activeLabel, createKind, offersWorkspaceFilter }: ListSource,
): ListFilter {
    // A label that a user deleted is no filter any more, also when a saved view still names it. Until the labels are
    // loaded, the Overview cannot tell which label that is, and keeps all.
    const filterLabelIds = computed(() => {
        const labelIds = parseFilter(query.value).labels;

        return hasLoadedLabels.value ? removeUnknownLabelIds(labelIds, labels.value) : labelIds;
    });

    // A view of one kind has no filter for the kind, Unused has none for unused items, and the list of a workspace has
    // none for workspaces: the list sets them already.
    const filter = computed<LayoutOverviewFilter>(() => {
        const parsed = parseFilter(query.value);

        return {
            ...parsed,
            kinds: createKind.value === null ? parsed.kinds : [],
            unused: view.value === 'unused' ? false : parsed.unused,
            inWorkspace: activeWorkspace.value === null ? parsed.inWorkspace : false,
            labels: activeLabel.value === null ? filterLabelIds.value : [],
        };
    });

    return {
        filterLabelIds,
        filter,
        hasFilter: computed(() => isFilterActive(filter.value)),

        // A filter that is set stays offered, so the merchant can remove it also when no workspace exists any more.
        offeredFilters: computed(() => {
            const isOffered: Record<FilterKey, boolean> = {
                kinds: createKind.value === null,
                statuses: true,
                labels: activeLabel.value === null,
                recent: true,
                unused: view.value !== 'unused',
                inWorkspace: offersWorkspaceFilter.value || filter.value.inWorkspace,
            };

            return (Object.keys(isOffered) as FilterKey[]).filter((key) => isOffered[key]);
        }),
    };
}

/**
 * The list of the Overview as the query of the route names it: the view or the list of a workspace, a label or a saved
 * view, the search, the filters, the sort order, the columns and the page, and the request that loads it. Each value
 * follows from the query and from what the Overview loaded; changing one is changing the query.
 *
 * @private
 * @sw-package discovery
 */
export default function useLayoutOverviewList(options: UseLayoutOverviewListOptions): UseLayoutOverviewListReturn {
    const { query, labels } = options;
    const source = useListSource(options);
    const listFilter = useListFilter(options, source);
    const { view, activeSavedView, createKind, offersWorkspaceFilter } = source;

    const sort = computed<LayoutOverviewSort>(() => {
        const field = queryValue(query.value, 'sort');

        if (!isLayoutOverviewSortField(field)) {
            return getDefaultSort(view.value);
        }

        return { field, direction: queryValue(query.value, 'direction') === 'asc' ? 'asc' : 'desc' };
    });

    const selectedColumns = computed(() => parseColumns(query.value.columns));

    // A view of one kind has no column for the kind, and the columns of labels and workspaces need one of them.
    const offeredColumns = computed(() => {
        const isOffered: Partial<Record<LayoutOverviewColumn, boolean>> = {
            kind: createKind.value === null,
            labels: labels.value.length > 0,
            workspaces: offersWorkspaceFilter.value,
        };

        return LAYOUT_OVERVIEW_COLUMNS.filter((column) => isOffered[column] !== false);
    });

    const request = computed(() => {
        return getOverviewRequest(query.value, view.value, sort.value, listFilter.filterLabelIds.value);
    });

    return {
        ...source,
        ...listFilter,
        search: computed(() => queryValue(query.value, 'search')),
        sort,
        pagination: computed(() => parsePagination(query.value)),
        selectedId: computed(() => queryValue(query.value, 'selected')),
        selectedColumns,
        offeredColumns,
        tableColumns: computed(() => offeredColumns.value.filter((column) => selectedColumns.value.includes(column))),

        // A view stores filters, a sort order and columns. Once the merchant changed one of them, the Overview offers
        // to reset the change.
        isViewChanged: computed(() => {
            if (activeSavedView.value !== null) {
                return isQueryDifferentFromSavedViewState(query.value, activeSavedView.value.state);
            }

            return (
                listFilter.hasFilter.value ||
                isLayoutOverviewSortField(queryValue(query.value, 'sort')) ||
                typeof query.value.columns === 'string'
            );
        }),

        // Whether the merchant changed which items the view lists. Only then does a reset bring back items to an empty
        // list: a reset of the sort order or the columns lists the same items.
        isFilterChanged: computed(() => {
            if (activeSavedView.value !== null) {
                return isQueryDifferentFromSavedViewState(query.value, activeSavedView.value.state, true);
            }

            return listFilter.hasFilter.value;
        }),

        // What a new saved view stores: the filters, the sort order and the columns of the route.
        savedViewState: computed(() => getSavedViewStateFromQuery(query.value)),
        request,
        // What decides the items of the page: a change loads the page again.
        requestKey: computed(() => getOverviewRequestKey(request.value)),
        // The list that the selection belongs to: a different view, workspace or label clears the selection.
        listKey: computed(() => [view.value, request.value.workspaceId, request.value.labelId].join('|')),
    };
}
