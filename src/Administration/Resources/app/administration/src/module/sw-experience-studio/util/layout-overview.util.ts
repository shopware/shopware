import type { LocationQueryRaw } from 'vue-router';
import type {
    ContentSystemLayoutOverviewKind,
    ContentSystemLayoutOverviewStatus,
} from 'src/core/service/api/content-system-layout-overview.api.service';

/**
 * The longest name the server stores for a layout, a label, a saved view and a workspace.
 *
 * @private
 * @sw-package discovery
 */
export const LAYOUT_OVERVIEW_MAX_NAME_LENGTH = 255;

/**
 * @private
 * @sw-package discovery
 */
export type LayoutOverviewView = 'all' | ContentSystemLayoutOverviewKind | 'unused';

/**
 * @private
 * @sw-package discovery
 */
export type LayoutOverviewSortField = 'name' | 'kind' | 'status' | 'lastEdit' | 'usage';

/**
 * @private
 * @sw-package discovery
 */
export type LayoutOverviewSortDirection = 'asc' | 'desc';

/**
 * @private
 * @sw-package discovery
 */
export interface LayoutOverviewSort {
    field: LayoutOverviewSortField;
    direction: LayoutOverviewSortDirection;
}

/**
 * The filters of a view. Two values of one filter list the items that match one of them; two different filters list
 * only the items that match both. The server applies them, see `getOverviewRequest`.
 *
 * @private
 * @sw-package discovery
 */
export interface LayoutOverviewFilter {
    kinds: ContentSystemLayoutOverviewKind[];
    statuses: ContentSystemLayoutOverviewStatus[];
    /** Only the items that were edited in the last 7 days. */
    recent: boolean;
    /** Only the unused items. */
    unused: boolean;
    /** Only the items that are in at least one workspace. */
    inWorkspace: boolean;
    /** The ids of labels: only the items that have one of them. */
    labels: string[];
}

/**
 * The columns the table can show next to the name, which it always shows.
 *
 * @private
 * @sw-package discovery
 */
export type LayoutOverviewColumn = 'status' | 'lastEdit' | 'usage' | 'kind' | 'labels' | 'workspaces' | 'created';

/**
 * @private
 * @sw-package discovery
 */
export const LAYOUT_OVERVIEW_FILTER_KINDS: ContentSystemLayoutOverviewKind[] = [
    'product',
    'category',
    'landing_page',
];

/**
 * @private
 * @sw-package discovery
 */
export const LAYOUT_OVERVIEW_FILTER_STATUSES: ContentSystemLayoutOverviewStatus[] = [
    'published',
    'unpublished_changes',
];

/**
 * All columns in the order the table shows them.
 *
 * @private
 * @sw-package discovery
 */
export const LAYOUT_OVERVIEW_COLUMNS: LayoutOverviewColumn[] = [
    'status',
    'lastEdit',
    'usage',
    'kind',
    'labels',
    'workspaces',
    'created',
];

/**
 * The columns a view shows until the merchant selects different ones: all of them. The Overview leaves out a column
 * it does not offer, for example the labels while no label exists.
 *
 * @private
 * @sw-package discovery
 */
export const LAYOUT_OVERVIEW_DEFAULT_COLUMNS: readonly LayoutOverviewColumn[] = LAYOUT_OVERVIEW_COLUMNS;

/**
 * The views in the order the Overview lists them. Unused is last and only listed while an item is unused.
 */
const LAYOUT_OVERVIEW_VIEWS: LayoutOverviewView[] = [
    'all',
    'product',
    'category',
    'landing_page',
    'unused',
];

/**
 * @private
 * @sw-package discovery
 */
export const LAYOUT_OVERVIEW_SORT_FIELDS: LayoutOverviewSortField[] = [
    'name',
    'kind',
    'status',
    'lastEdit',
    'usage',
];

/**
 * @private
 * @sw-package discovery
 */
export function isLayoutOverviewView(value: unknown): value is LayoutOverviewView {
    return LAYOUT_OVERVIEW_VIEWS.includes(value as LayoutOverviewView);
}

/**
 * @private
 * @sw-package discovery
 */
export function isLayoutOverviewSortField(value: unknown): value is LayoutOverviewSortField {
    return LAYOUT_OVERVIEW_SORT_FIELDS.includes(value as LayoutOverviewSortField);
}

/**
 * The views the Overview has, from the number of items of each view: Unused is left out while no item is unused.
 *
 * @private
 * @sw-package discovery
 */
export function getAvailableViews(counts: Record<LayoutOverviewView, number>): LayoutOverviewView[] {
    return LAYOUT_OVERVIEW_VIEWS.filter((view) => view !== 'unused' || counts.unused > 0);
}

/**
 * Each view starts with the latest edit at the top; Unused starts with the oldest edit.
 *
 * @private
 * @sw-package discovery
 */
export function getDefaultSort(view: LayoutOverviewView): LayoutOverviewSort {
    return { field: 'lastEdit', direction: view === 'unused' ? 'asc' : 'desc' };
}

/**
 * Whether the value has the format of an id, which the server needs for a workspace, a label and an item: it rejects
 * a request with an id of any other format.
 *
 * @private
 * @sw-package discovery
 */
export function isLayoutOverviewId(value: unknown): value is string {
    return typeof value === 'string' && /^[0-9a-f]{32}$/.test(value);
}

function listOf<T extends string>(value: unknown, allowed: T[]): T[] {
    if (typeof value !== 'string') {
        return [];
    }

    const values = value.split(',');

    return allowed.filter((entry) => values.includes(entry));
}

/**
 * Reads the filters from the query of the route. Values the Overview does not know are left out.
 *
 * @private
 * @sw-package discovery
 */
export function parseFilter(query: Record<string, unknown>): LayoutOverviewFilter {
    return {
        kinds: listOf(query.kinds, LAYOUT_OVERVIEW_FILTER_KINDS),
        statuses: listOf(query.statuses, LAYOUT_OVERVIEW_FILTER_STATUSES),
        recent: query.recent === '1',
        unused: query.unused === '1',
        inWorkspace: query.inWorkspace === '1',
        labels: typeof query.labels === 'string' ? query.labels.split(',').filter(isLayoutOverviewId) : [],
    };
}

/**
 * The filters as the query of the route stores them; a filter that is not set has no value.
 *
 * @private
 * @sw-package discovery
 */
export function serializeFilter(
    filter: LayoutOverviewFilter,
): Record<'kinds' | 'statuses' | 'recent' | 'unused' | 'inWorkspace' | 'labels', string | undefined> {
    return {
        kinds: filter.kinds.length > 0 ? filter.kinds.join(',') : undefined,
        statuses: filter.statuses.length > 0 ? filter.statuses.join(',') : undefined,
        recent: filter.recent ? '1' : undefined,
        unused: filter.unused ? '1' : undefined,
        inWorkspace: filter.inWorkspace ? '1' : undefined,
        labels: filter.labels.length > 0 ? filter.labels.join(',') : undefined,
    };
}

/**
 * @private
 * @sw-package discovery
 */
export function isFilterActive(filter: LayoutOverviewFilter): boolean {
    return (
        filter.kinds.length > 0 ||
        filter.statuses.length > 0 ||
        filter.labels.length > 0 ||
        filter.recent ||
        filter.unused ||
        filter.inWorkspace
    );
}

/**
 * Reads the columns of the table from the query of the route, in the order the table shows them.
 *
 * @private
 * @sw-package discovery
 */
export function parseColumns(value: unknown): LayoutOverviewColumn[] {
    return typeof value === 'string' ? listOf(value, LAYOUT_OVERVIEW_COLUMNS) : [...LAYOUT_OVERVIEW_DEFAULT_COLUMNS];
}

/**
 * The query without the keys that have no value.
 *
 * @private
 * @sw-package discovery
 */
export function cleanQuery(query: LocationQueryRaw): LocationQueryRaw {
    return Object.fromEntries(
        Object.entries(query).filter(([, value]) => value !== undefined && value !== null && value !== ''),
    );
}

/**
 * The names of the sales channels for a text, or `null` when the current user may not read one of them: then the text
 * names none of them.
 *
 * @private
 * @sw-package discovery
 */
export function joinSalesChannelNames(salesChannels: { name: string | null }[]): string | null {
    const names = salesChannels.map((salesChannel) => salesChannel.name);

    return names.every((name): name is string => name !== null) ? names.join(', ') : null;
}
