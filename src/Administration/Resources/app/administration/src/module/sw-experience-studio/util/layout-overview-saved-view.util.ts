import type { ContentSystemLayoutOverviewSavedViewState } from 'src/core/service/api/content-system-layout-overview-view.api.service';
import {
    LAYOUT_OVERVIEW_COLUMNS,
    LAYOUT_OVERVIEW_DEFAULT_COLUMNS,
    getDefaultSort,
    isLayoutOverviewSortField,
    isLayoutOverviewView,
    parseColumns,
    parseFilter,
    serializeFilter,
} from './layout-overview.util';
import type {
    LayoutOverviewColumn,
    LayoutOverviewFilter,
    LayoutOverviewSort,
    LayoutOverviewView,
} from './layout-overview.util';

/**
 * What a saved view stores: the view it starts from, the filters, the sort order and the columns. It does not store
 * the search, the selection, or the choice between grid and table.
 *
 * `sort` and `columns` are `null` while the view has the sort order and the columns its `baseView` starts with.
 *
 * @private
 * @sw-package discovery
 */
export interface LayoutOverviewSavedViewState {
    baseView: LayoutOverviewView;
    filter: LayoutOverviewFilter;
    sort: LayoutOverviewSort | null;
    columns: LayoutOverviewColumn[] | null;
}

/**
 * The part of the query of the route a saved view sets. A key without a value is not in the query.
 *
 * @private
 * @sw-package discovery
 */
export type LayoutOverviewSavedViewQuery = ReturnType<typeof serializeFilter> &
    Record<'view' | 'sort' | 'direction' | 'columns', string | undefined>;

// The keys of the query that change the order of the items and the columns, but not which items the list has.
const ORDER_KEYS: readonly (keyof LayoutOverviewSavedViewQuery)[] = [
    'sort',
    'direction',
    'columns',
];

function isSameList(a: readonly string[], b: readonly string[]): boolean {
    return a.length === b.length && a.every((entry, index) => entry === b[index]);
}

/**
 * The stored filters as the query of the route names them: a list as its values with commas, a filter that is on as
 * `1`. `parseFilter` reads the filters from it like from the route, so it alone decides which filters and values the
 * Overview knows, and a new filter of the Overview needs no change here.
 */
function getFilterQuery(filter: unknown): Record<string, unknown> {
    if (typeof filter !== 'object' || filter === null) {
        return {};
    }

    return Object.fromEntries(
        Object.entries(filter).map(
            ([
                key,
                value,
            ]: [
                string,
                unknown,
            ]) => {
                return [key, Array.isArray(value) ? value.join(',') : value === true ? '1' : undefined];
            },
        ),
    );
}

/**
 * The state without the values the Overview does not know, and with `null` for the sort order and the columns the
 * view starts with. Two states that show the same list are equal after this.
 */
function normalizeState(state: ContentSystemLayoutOverviewSavedViewState): LayoutOverviewSavedViewState {
    const baseView = isLayoutOverviewView(state.baseView) ? state.baseView : 'all';
    const defaultSort = getDefaultSort(baseView);
    const sort =
        state.sort && isLayoutOverviewSortField(state.sort.field)
            ? { field: state.sort.field, direction: state.sort.direction === 'asc' ? ('asc' as const) : ('desc' as const) }
            : null;
    const columns = Array.isArray(state.columns)
        ? LAYOUT_OVERVIEW_COLUMNS.filter((column) => state.columns?.includes(column))
        : null;

    return {
        baseView,
        filter: parseFilter(getFilterQuery(state.filter)),
        sort: sort && (sort.field !== defaultSort.field || sort.direction !== defaultSort.direction) ? sort : null,
        columns: columns && !isSameList(columns, LAYOUT_OVERVIEW_DEFAULT_COLUMNS) ? columns : null,
    };
}

/**
 * Reads what a saved view stores from the query of the route. The search and the selection are not part of it.
 *
 * @private
 * @sw-package discovery
 */
export function getSavedViewStateFromQuery(query: Record<string, unknown>): LayoutOverviewSavedViewState {
    const field = typeof query.sort === 'string' ? query.sort : '';
    const filter = parseFilter(query);
    // The list of a label has no view of its own to start from: the saved view lists the same items with a filter.
    const [labelId] = parseFilter({ labels: query.label }).labels;

    if (labelId !== undefined && !filter.labels.includes(labelId)) {
        filter.labels = [
            labelId,
            ...filter.labels,
        ];
    }

    return normalizeState({
        baseView: typeof query.view === 'string' ? query.view : 'all',
        filter,
        sort: field === '' ? null : { field, direction: query.direction === 'asc' ? 'asc' : 'desc' },
        columns: typeof query.columns === 'string' ? parseColumns(query.columns) : null,
    });
}

/**
 * The query of the route that shows a saved view. The state of the server is read here, so a value the Overview
 * does not know is left out.
 *
 * @private
 * @sw-package discovery
 */
export function getQueryFromSavedViewState(state: ContentSystemLayoutOverviewSavedViewState): LayoutOverviewSavedViewQuery {
    const { baseView, filter, sort, columns } = normalizeState(state);

    return {
        view: baseView === 'all' ? undefined : baseView,
        ...serializeFilter(filter),
        sort: sort?.field,
        direction: sort?.direction,
        // The table always shows the name, so a view can have no column next to it.
        columns: columns === null ? undefined : columns.join(',') || 'none',
    };
}

/**
 * Whether the query of the route shows something else than the saved view: a different filter, sort order or column.
 * The Overview then offers to reset the change or to save it. With `onlyItems`, only a change of the items counts: a
 * different view or filter, not a different sort order or column.
 *
 * @private
 * @sw-package discovery
 */
export function isQueryDifferentFromSavedViewState(
    query: Record<string, unknown>,
    state: ContentSystemLayoutOverviewSavedViewState,
    onlyItems = false,
): boolean {
    const current = getQueryFromSavedViewState(getSavedViewStateFromQuery(query));
    const saved = getQueryFromSavedViewState(state);

    return (Object.keys(saved) as (keyof LayoutOverviewSavedViewQuery)[])
        .filter((key) => !onlyItems || !ORDER_KEYS.includes(key))
        .some((key) => current[key] !== saved[key]);
}
