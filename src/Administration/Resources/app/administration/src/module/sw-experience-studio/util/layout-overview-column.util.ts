import { LAYOUT_OVERVIEW_COLUMNS, LAYOUT_OVERVIEW_DEFAULT_COLUMNS, isLayoutOverviewSortField } from './layout-overview.util';
import type {
    LayoutOverviewColumn,
    LayoutOverviewSort,
    LayoutOverviewSortDirection,
    LayoutOverviewSortField,
} from './layout-overview.util';

const COLUMN_SNIPPETS: Partial<Record<LayoutOverviewColumn, string>> = {
    workspaces: 'sw-experience-studio.overview.workspace.column',
    labels: 'sw-experience-studio.overview.label.title',
    created: 'sw-experience-studio.overview.details.created',
};

/**
 * The name of a column of the table, which is the name of its sort field when the table sorts by it.
 *
 * @private
 * @sw-package discovery
 */
export function getColumnLabel(t: (key: string) => string, column: LayoutOverviewColumn | 'name'): string {
    return t(COLUMN_SNIPPETS[column as LayoutOverviewColumn] ?? `sw-experience-studio.overview.sort.${column}`);
}

/**
 * @private
 * @sw-package discovery
 */
export function isSortableColumn(column: LayoutOverviewColumn): column is LayoutOverviewSortField & LayoutOverviewColumn {
    return isLayoutOverviewSortField(column);
}

/**
 * The direction of the sort by a field: the other one for the current field, and for a different field the one it
 * starts with. Dates and numbers start with the newest or the highest value.
 *
 * @private
 * @sw-package discovery
 */
export function getNextDirection(sort: LayoutOverviewSort, field: LayoutOverviewSortField): LayoutOverviewSortDirection {
    if (sort.field === field) {
        return sort.direction === 'asc' ? 'desc' : 'asc';
    }

    return field === 'lastEdit' || field === 'usage' ? 'desc' : 'asc';
}

/**
 * @private
 * @sw-package discovery
 */
export function getAriaSort(sort: LayoutOverviewSort, field: LayoutOverviewSortField): 'ascending' | 'descending' | 'none' {
    if (sort.field !== field) {
        return 'none';
    }

    return sort.direction === 'asc' ? 'ascending' : 'descending';
}

/**
 * The selected columns with the column added when it was not selected, and removed when it was, in the order of the
 * table.
 *
 * @private
 * @sw-package discovery
 */
export function toggleColumn(selected: LayoutOverviewColumn[], column: LayoutOverviewColumn): LayoutOverviewColumn[] {
    return LAYOUT_OVERVIEW_COLUMNS.filter((entry) =>
        entry === column ? !selected.includes(entry) : selected.includes(entry),
    );
}

/**
 * The value of the query for the selected columns: none for the default columns, and `none` for no column, so an
 * empty selection differs from the default.
 *
 * @private
 * @sw-package discovery
 */
export function serializeColumns(columns: LayoutOverviewColumn[]): string | undefined {
    const ordered = LAYOUT_OVERVIEW_COLUMNS.filter((column) => columns.includes(column));

    if (ordered.join(',') === LAYOUT_OVERVIEW_DEFAULT_COLUMNS.join(',')) {
        return undefined;
    }

    return ordered.join(',') || 'none';
}
