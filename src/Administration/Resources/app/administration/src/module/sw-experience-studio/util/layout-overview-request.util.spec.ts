/**
 * @sw-package discovery
 */
import { getOverviewRequest, getOverviewRequestKey, isSearchChange } from './layout-overview-request.util';

const LEGAL = 'a'.repeat(32);
const SPRING = 'b'.repeat(32);
const SUMMER_SALE = 'c'.repeat(32);
const lastEdit = { field: 'lastEdit', direction: 'desc' } as const;

describe('module/sw-experience-studio/util/layout-overview-request.util', () => {
    /** @characterization */
    it('asks for the page of the view with the search, the filters, the sort order and the selection of the route', () => {
        const query = {
            view: 'landing_page',
            search: 'sale',
            statuses: 'published',
            recent: '1',
            labels: LEGAL,
            sort: 'name',
            direction: 'asc',
            page: '2',
            limit: '10',
            selected: SUMMER_SALE,
        };

        expect(getOverviewRequest(query, 'landing_page', { field: 'name', direction: 'asc' })).toEqual({
            view: 'landing_page',
            workspaceId: null,
            labelId: null,
            term: 'sale',
            kinds: [],
            statuses: ['published'],
            recent: true,
            unused: false,
            inWorkspace: false,
            labelIds: [LEGAL],
            sort: 'name',
            direction: 'asc',
            page: 2,
            limit: 10,
            selectedId: SUMMER_SALE,
        });
    });

    /** @characterization */
    it('leaves out the filters that the view, the workspace or the label of the list sets already', () => {
        const filters = { kinds: 'product', unused: '1', inWorkspace: '1', labels: LEGAL };

        expect(getOverviewRequest(filters, 'product', lastEdit)).toMatchObject({ kinds: [], unused: true });
        expect(getOverviewRequest(filters, 'unused', lastEdit)).toMatchObject({ kinds: ['product'], unused: false });
        expect(getOverviewRequest({ ...filters, workspace: SPRING }, 'all', lastEdit)).toMatchObject({
            workspaceId: SPRING,
            labelId: null,
            inWorkspace: false,
            labelIds: [LEGAL],
        });
        expect(getOverviewRequest({ ...filters, label: LEGAL }, 'all', lastEdit)).toMatchObject({
            labelId: LEGAL,
            inWorkspace: true,
            labelIds: [],
        });
    });

    /**
     * The server rejects an id of any other format, so a hand-edited query would show the load error again and again.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('asks for no workspace, label or selected item whose id has not the format of an id', () => {
        expect(getOverviewRequest({ workspace: 'spring', selected: 'abc' }, 'all', lastEdit)).toMatchObject({
            workspaceId: null,
            labelId: null,
            selectedId: null,
        });
        expect(getOverviewRequest({ label: LEGAL.toUpperCase() }, 'all', lastEdit).labelId).toBeNull();
        expect(getOverviewRequest({ label: `${LEGAL}0` }, 'all', lastEdit).labelId).toBeNull();
    });

    /** @characterization */
    it('asks for the label filter that the Overview shows instead of the one of the query', () => {
        expect(getOverviewRequest({ labels: `${LEGAL},${SPRING}` }, 'all', lastEdit, [LEGAL]).labelIds).toEqual([LEGAL]);
        expect(getOverviewRequest({ label: LEGAL }, 'all', lastEdit, [SPRING]).labelIds).toEqual([]);
    });

    /** @characterization */
    it('sends no search text longer than the server takes', () => {
        expect(getOverviewRequest({ search: 'x'.repeat(300) }, 'all', lastEdit).term).toHaveLength(255);
    });

    /** @characterization */
    it('waits for the end of the typing only when the search text alone changes', () => {
        const key = (query: Record<string, string>) => getOverviewRequestKey(getOverviewRequest(query, 'all', lastEdit));

        expect(key({ selected: SUMMER_SALE })).toBe(key({}));
        expect(isSearchChange(key({ search: 'sal' }), key({ search: 'sa' }))).toBe(true);
        expect(isSearchChange(key({ search: 'sale' }), key({ search: 'sal', page: '3' }))).toBe(true);
        expect(isSearchChange(key({ search: 'sale', recent: '1' }), key({ search: 'sal' }))).toBe(false);
        expect(isSearchChange(key({ page: '2' }), key({}))).toBe(false);
    });
});
