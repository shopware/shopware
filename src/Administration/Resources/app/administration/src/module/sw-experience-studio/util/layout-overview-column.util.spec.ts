/**
 * @sw-package discovery
 */
import { LAYOUT_OVERVIEW_COLUMNS } from './layout-overview.util';
import {
    getAriaSort,
    getColumnLabel,
    getNextDirection,
    isSortableColumn,
    serializeColumns,
    toggleColumn,
} from './layout-overview-column.util';

function t(key: string): string {
    return key;
}

describe('module/sw-experience-studio/util/layout-overview-column.util', () => {
    /** @characterization */
    it.each([
        ['workspaces', 'sw-experience-studio.overview.workspace.column'],
        ['labels', 'sw-experience-studio.overview.label.title'],
        ['created', 'sw-experience-studio.overview.details.created'],
        ['name', 'sw-experience-studio.overview.sort.name'],
        ['lastEdit', 'sw-experience-studio.overview.sort.lastEdit'],
        ['status', 'sw-experience-studio.overview.sort.status'],
    ] as const)('names the %s column with the snippet %s', (column, snippet) => {
        expect(getColumnLabel(t, column)).toBe(snippet);
    });

    /** @characterization */
    it('sorts only by the columns that are sort fields', () => {
        expect(LAYOUT_OVERVIEW_COLUMNS.filter(isSortableColumn)).toEqual([
            'status',
            'lastEdit',
            'usage',
            'kind',
        ]);
    });

    /** @characterization */
    it('turns the direction around for the current sort field', () => {
        expect(getNextDirection({ field: 'name', direction: 'asc' }, 'name')).toBe('desc');
        expect(getNextDirection({ field: 'lastEdit', direction: 'desc' }, 'lastEdit')).toBe('asc');
    });

    /**
     * Dates and numbers start with the newest or the highest value, text starts from A.
     * @characterization
     */
    it.each([
        ['lastEdit', 'name', 'desc'],
        ['usage', 'name', 'desc'],
        ['name', 'lastEdit', 'asc'],
        ['kind', 'lastEdit', 'asc'],
        ['status', 'lastEdit', 'asc'],
    ] as const)('starts a sort by %s after a sort by %s with %s', (field, current, direction) => {
        expect(getNextDirection({ field: current, direction: 'asc' }, field)).toBe(direction);
        expect(getNextDirection({ field: current, direction: 'desc' }, field)).toBe(direction);
    });

    /** @characterization */
    it('marks only the sorted column for assistive technology', () => {
        expect(getAriaSort({ field: 'name', direction: 'asc' }, 'name')).toBe('ascending');
        expect(getAriaSort({ field: 'name', direction: 'desc' }, 'name')).toBe('descending');
        expect(getAriaSort({ field: 'name', direction: 'asc' }, 'usage')).toBe('none');
    });

    /** @characterization */
    it('adds a column at its place in the table, and removes a selected one', () => {
        expect(toggleColumn(['created', 'status'], 'kind')).toEqual([
            'status',
            'kind',
            'created',
        ]);
        expect(toggleColumn(['status', 'kind', 'created'], 'kind')).toEqual([
            'status',
            'created',
        ]);
        expect(toggleColumn(['status'], 'status')).toEqual([]);
    });

    /** @characterization */
    it('keeps the given selection unchanged', () => {
        const selected = ['created', 'status'] as const;
        const given = [...selected];

        toggleColumn(given, 'kind');
        toggleColumn(given, 'status');

        expect(given).toEqual(selected);
    });

    /**
     * The default columns need no query value, and `none` tells an empty selection apart from the default.
     * @characterization
     */
    it('stores no value for the default columns, `none` for no column, and the others in the order of the table', () => {
        expect(serializeColumns([...LAYOUT_OVERVIEW_COLUMNS])).toBeUndefined();
        expect(serializeColumns([...LAYOUT_OVERVIEW_COLUMNS].reverse())).toBeUndefined();
        expect(serializeColumns([])).toBe('none');
        expect(serializeColumns(['created', 'status', 'usage'])).toBe('status,usage,created');
    });
});
