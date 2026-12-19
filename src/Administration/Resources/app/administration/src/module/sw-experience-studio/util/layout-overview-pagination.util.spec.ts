/**
 * @sw-package discovery
 */
import { parsePagination, serializePagination, withPageOfChange } from './layout-overview-pagination.util';

describe('module/sw-experience-studio/util/layout-overview-pagination.util', () => {
    /** @characterization */
    it('reads the page and the number of items on each page from the query, with the first page of 25 as default', () => {
        expect(parsePagination({})).toEqual({ page: 1, limit: 25 });
        expect(parsePagination({ page: '3', limit: '50' })).toEqual({ page: 3, limit: 50 });
        expect(parsePagination({ page: '0', limit: '30' })).toEqual({ page: 1, limit: 25 });
        expect(parsePagination({ page: '2.5', limit: 'all' })).toEqual({ page: 1, limit: 25 });
    });

    /**
     * The server rejects a page that it cannot read as an integer, and lists the last page for a page after it.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('asks for the highest page that the server reads instead of a higher page of the query', () => {
        expect(parsePagination({ page: '1e30' })).toEqual({ page: Number.MAX_SAFE_INTEGER, limit: 25 });
        expect(parsePagination({ page: String(Number.MAX_SAFE_INTEGER) }).page).toBe(Number.MAX_SAFE_INTEGER);
        expect(parsePagination({ page: 'Infinity' }).page).toBe(1);
    });

    /** @characterization */
    it('leaves the first page and the default number of items out of the query', () => {
        expect(serializePagination({ page: 1, limit: 25 })).toEqual({ page: undefined, limit: undefined });
        expect(serializePagination({ page: 2, limit: 10 })).toEqual({ page: '2', limit: '10' });
    });

    /** @characterization */
    it('starts at the first page when a change of the query changes the items of the list or their order', () => {
        expect(withPageOfChange({ search: 'sale' })).toEqual({ page: undefined, search: 'sale' });
        expect(withPageOfChange({ sort: 'name', direction: 'asc' })).toEqual({
            page: undefined,
            sort: 'name',
            direction: 'asc',
        });
        expect(withPageOfChange({ selected: 'summer-sale' })).toEqual({ selected: 'summer-sale' });
        expect(withPageOfChange({ columns: 'kind' })).toEqual({ columns: 'kind' });
        expect(withPageOfChange({ page: '2', limit: '10' })).toEqual({ page: '2', limit: '10' });
    });
});
