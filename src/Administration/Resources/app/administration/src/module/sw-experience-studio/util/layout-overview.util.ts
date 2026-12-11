import type {
    ContentSystemLayoutOverviewItem,
    ContentSystemLayoutOverviewKind,
} from 'src/core/service/api/content-system-layout-overview.api.service';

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
 * @private
 * @sw-package discovery
 */
export interface LayoutOverviewListOptions {
    view: LayoutOverviewView;
    search: string;
    sort: LayoutOverviewSort;
}

const KIND_ORDER: (ContentSystemLayoutOverviewKind | null)[] = [
    'product',
    'category',
    'landing_page',
    null,
];

const STATUS_ORDER = [
    'published',
    'unpublished_changes',
];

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
 * @private
 * @sw-package discovery
 */
export function filterByView(
    items: ContentSystemLayoutOverviewItem[],
    view: LayoutOverviewView,
): ContentSystemLayoutOverviewItem[] {
    if (view === 'all') {
        return items;
    }

    if (view === 'unused') {
        return items.filter((item) => item.unused);
    }

    return items.filter((item) => item.kind === view);
}

/**
 * The number of items in each view.
 *
 * @private
 * @sw-package discovery
 */
export function countByView(items: ContentSystemLayoutOverviewItem[]): Record<LayoutOverviewView, number> {
    return LAYOUT_OVERVIEW_VIEWS.reduce(
        (counts, view) => {
            counts[view] = filterByView(items, view).length;

            return counts;
        },
        {} as Record<LayoutOverviewView, number>,
    );
}

/**
 * The views the Overview has for these items: Unused is left out while no item is unused.
 *
 * @private
 * @sw-package discovery
 */
export function getAvailableViews(items: ContentSystemLayoutOverviewItem[]): LayoutOverviewView[] {
    const hasUnusedItems = items.some((item) => item.unused);

    return LAYOUT_OVERVIEW_VIEWS.filter((view) => view !== 'unused' || hasUnusedItems);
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
 * @private
 * @sw-package discovery
 */
export function searchByName(items: ContentSystemLayoutOverviewItem[], search: string): ContentSystemLayoutOverviewItem[] {
    const term = search.trim().toLocaleLowerCase();

    if (term === '') {
        return items;
    }

    return items.filter((item) => item.name.toLocaleLowerCase().includes(term));
}

function compareByField(
    a: ContentSystemLayoutOverviewItem,
    b: ContentSystemLayoutOverviewItem,
    field: LayoutOverviewSortField,
): number {
    switch (field) {
        case 'kind':
            return KIND_ORDER.indexOf(a.kind) - KIND_ORDER.indexOf(b.kind);
        case 'status':
            return STATUS_ORDER.indexOf(a.status) - STATUS_ORDER.indexOf(b.status);
        case 'lastEdit':
            return Date.parse(a.lastEditedAt) - Date.parse(b.lastEditedAt);
        case 'usage':
            return (a.usage ?? -1) - (b.usage ?? -1);
        default:
            return a.name.localeCompare(b.name);
    }
}

/**
 * Sorts a copy of the items. Items that are equal in the sort field keep the order of their names.
 *
 * @private
 * @sw-package discovery
 */
export function sortItems(
    items: ContentSystemLayoutOverviewItem[],
    sort: LayoutOverviewSort,
): ContentSystemLayoutOverviewItem[] {
    const factor = sort.direction === 'asc' ? 1 : -1;

    return [...items].sort((a, b) => {
        return factor * compareByField(a, b, sort.field) || a.name.localeCompare(b.name);
    });
}

/**
 * The items a view lists for a search text and a sort order.
 *
 * @private
 * @sw-package discovery
 */
export function listItems(
    items: ContentSystemLayoutOverviewItem[],
    options: LayoutOverviewListOptions,
): ContentSystemLayoutOverviewItem[] {
    return sortItems(searchByName(filterByView(items, options.view), options.search), options.sort);
}
