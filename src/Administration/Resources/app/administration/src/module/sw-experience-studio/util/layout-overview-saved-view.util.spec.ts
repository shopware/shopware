/**
 * @sw-package discovery
 */
import type { ContentSystemLayoutOverviewSavedViewState } from 'src/core/service/api/content-system-layout-overview-view.api.service';
import {
    getQueryFromSavedViewState,
    getSavedViewStateFromQuery,
    isQueryDifferentFromSavedViewState,
} from './layout-overview-saved-view.util';
import { LAYOUT_OVERVIEW_DEFAULT_COLUMNS, parseFilter, serializeFilter } from './layout-overview.util';

/** No filter is set, whichever filters the Overview has. */
const noFilter = parseFilter({});
const noFilterQuery = serializeFilter(noFilter);
const defaultColumns = LAYOUT_OVERVIEW_DEFAULT_COLUMNS.join(',');
/** A table the merchant changed: without the labels and the workspaces, and with the time of creation added again. */
const moreColumns = 'status,lastEdit,usage,kind,created';

const offlinePagesQuery = {
    kinds: 'landing_page',
    unused: '1',
    sort: 'name',
    direction: 'asc',
    columns: moreColumns,
};

const offlinePagesState: ContentSystemLayoutOverviewSavedViewState = {
    baseView: 'all',
    filter: { ...noFilter, kinds: ['landing_page'], unused: true },
    sort: { field: 'name', direction: 'asc' },
    columns: [
        'status',
        'lastEdit',
        'usage',
        'kind',
        'created',
    ],
};

/**
 * What a saved view stores, see rules R6, R13 and R15 of specs/content/experience-studio/layout-overview.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/util/layout-overview-saved-view.util', () => {
    /** @behavior */
    it('stores the filters, the sort order and the columns of the Overview @spec:ES-OVERVIEW-018', () => {
        expect(getSavedViewStateFromQuery(offlinePagesQuery)).toEqual(offlinePagesState);
    });

    /** @behavior */
    it('stores neither the search, the selection nor the choice between grid and table @spec:ES-OVERVIEW-018', () => {
        const state = getSavedViewStateFromQuery({
            ...offlinePagesQuery,
            search: 'sale',
            selected: 'layout-1',
            displayMode: 'grid',
        });

        expect(state).toEqual(offlinePagesState);
        expect(Object.keys(state).sort()).toEqual([
            'baseView',
            'columns',
            'filter',
            'sort',
        ]);
    });

    /** @behavior */
    it('shows a saved view with the same filters, sort order and columns again @spec:ES-OVERVIEW-018', () => {
        expect(getQueryFromSavedViewState(offlinePagesState)).toEqual({
            ...noFilterQuery,
            view: undefined,
            ...offlinePagesQuery,
        });
    });

    /** @characterization */
    it('stores the view a saved view starts from', () => {
        const state = getSavedViewStateFromQuery({
            view: 'landing_page',
            statuses: 'published,unpublished_changes',
            recent: '1',
        });

        expect(state).toEqual({
            baseView: 'landing_page',
            filter: {
                ...noFilter,
                statuses: [
                    'published',
                    'unpublished_changes',
                ],
                recent: true,
            },
            sort: null,
            columns: null,
        });
        expect(getQueryFromSavedViewState(state)).toEqual({
            ...noFilterQuery,
            view: 'landing_page',
            statuses: 'published,unpublished_changes',
            recent: '1',
            sort: undefined,
            direction: undefined,
            columns: undefined,
        });
    });

    /** @characterization */
    it('stores the label of the list of a label as a filter, so the saved view lists the same items', () => {
        const labelId = '0191c0a8b1f27d0e9a3c5e7f9b1d3f50';

        expect(getSavedViewStateFromQuery({ label: labelId, statuses: 'published' }).filter).toEqual(
            expect.objectContaining({ labels: [labelId], statuses: ['published'] }),
        );
        expect(getSavedViewStateFromQuery({ label: labelId, labels: labelId }).filter.labels).toEqual([labelId]);
    });

    /** @characterization */
    it('stores no sort order and no columns for a view that has the ones the Overview starts with', () => {
        const startState = { baseView: 'all', filter: noFilter, sort: null, columns: null };

        expect(getSavedViewStateFromQuery({})).toEqual(startState);
        expect(getSavedViewStateFromQuery({ sort: 'lastEdit', direction: 'desc', columns: defaultColumns })).toEqual(
            startState,
        );
        expect(getSavedViewStateFromQuery({ view: 'unused', sort: 'lastEdit', direction: 'asc' }).sort).toBeNull();
        expect(getSavedViewStateFromQuery({ view: 'unused', sort: 'lastEdit', direction: 'desc' }).sort).toEqual({
            field: 'lastEdit',
            direction: 'desc',
        });
    });

    /** @characterization */
    it('stores and restores the filter for items in a workspace', () => {
        const state = getSavedViewStateFromQuery({ inWorkspace: '1' });

        expect(state.filter).toEqual({ ...noFilter, inWorkspace: true });
        expect(getQueryFromSavedViewState(state).inWorkspace).toBe('1');
        expect(isQueryDifferentFromSavedViewState({ inWorkspace: '1' }, state)).toBe(false);
        expect(isQueryDifferentFromSavedViewState({}, state)).toBe(true);
    });

    /** @characterization */
    it('stores a table that shows only the name column', () => {
        const state = getSavedViewStateFromQuery({ columns: 'none' });

        expect(state.columns).toEqual([]);
        expect(getQueryFromSavedViewState(state).columns).toBe('none');
    });

    /** @characterization */
    it('leaves out what the Overview does not know', () => {
        expect(
            getSavedViewStateFromQuery({ view: 'blog', kinds: 'product,blog', sort: 'author', columns: 'status,author' }),
        ).toEqual({
            baseView: 'all',
            filter: { ...noFilter, kinds: ['product'] },
            sort: null,
            columns: ['status'],
        });

        const stored = {
            baseView: 'blog',
            filter: {
                kinds: [
                    'blog',
                    'product',
                ],
                statuses: 'published',
                recent: 'yes',
                unused: true,
                author: ['anna'],
            },
            sort: { field: 'author', direction: 'asc' },
            columns: [
                'author',
                'created',
                'status',
            ],
        } as unknown as ContentSystemLayoutOverviewSavedViewState;

        expect(getQueryFromSavedViewState(stored)).toEqual({
            ...noFilterQuery,
            view: undefined,
            kinds: 'product',
            unused: '1',
            sort: undefined,
            direction: undefined,
            columns: 'status,created',
        });
    });

    /** @characterization */
    it('shows the list without a filter for a stored state that has no filters', () => {
        const stored = { baseView: 'product', filter: null, sort: null, columns: null };

        expect(getQueryFromSavedViewState(stored as unknown as ContentSystemLayoutOverviewSavedViewState)).toEqual({
            ...noFilterQuery,
            view: 'product',
            sort: undefined,
            direction: undefined,
            columns: undefined,
        });
    });

    /** @behavior */
    it('finds no difference between a saved view and the Overview that shows it @spec:ES-OVERVIEW-018', () => {
        expect(isQueryDifferentFromSavedViewState(offlinePagesQuery, offlinePagesState)).toBe(false);
        expect(
            isQueryDifferentFromSavedViewState(
                { ...offlinePagesQuery, search: 'sale', selected: 'layout-1' },
                offlinePagesState,
            ),
        ).toBe(false);
        expect(isQueryDifferentFromSavedViewState(getQueryFromSavedViewState(offlinePagesState), offlinePagesState)).toBe(
            false,
        );
    });

    /**
     * Rule R13: once a filter, the sort order or a column differs from the view, the Overview offers to reset the
     * change or to save it.
     * @behavior
     */
    it.each([
        ['a filter value is added', { ...offlinePagesQuery, kinds: 'product,landing_page' }],
        ['a filter is removed', { ...offlinePagesQuery, unused: undefined }],
        ['a filter is added', { ...offlinePagesQuery, recent: '1' }],
        ['the sort order is reversed', { ...offlinePagesQuery, direction: 'desc' }],
        ['the list is sorted by a different field', { ...offlinePagesQuery, sort: 'usage' }],
        ['the sort order is reset', { ...offlinePagesQuery, sort: undefined, direction: undefined }],
        ['a column is removed', { ...offlinePagesQuery, columns: defaultColumns }],
        ['the columns are reset', { ...offlinePagesQuery, columns: undefined }],
        ['a different view is selected', { ...offlinePagesQuery, view: 'landing_page' }],
    ])('finds a difference to a saved view when %s', (_case, query) => {
        expect(isQueryDifferentFromSavedViewState(query, offlinePagesState)).toBe(true);
    });

    /** @characterization */
    it('finds no difference when the Overview names the sort order and the columns a view starts with', () => {
        const state = { baseView: 'all', filter: noFilter, sort: null, columns: null };

        expect(isQueryDifferentFromSavedViewState({}, state)).toBe(false);
        expect(
            isQueryDifferentFromSavedViewState({ sort: 'lastEdit', direction: 'desc', columns: defaultColumns }, state),
        ).toBe(false);
        expect(isQueryDifferentFromSavedViewState({ kinds: 'product' }, state)).toBe(true);
    });
});
