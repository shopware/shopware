import type { LocationQuery, LocationQueryRaw } from 'vue-router';

/**
 * @private
 * @sw-package discovery
 */
export interface LayoutOverviewPagination {
    page: number;
    /** The number of items on each page. */
    limit: number;
}

/**
 * The numbers of items on each page that the merchant chooses from.
 *
 * @private
 * @sw-package discovery
 */
export const LAYOUT_OVERVIEW_PAGE_LIMITS = [
    10,
    25,
    50,
];

const DEFAULT_PAGE_LIMIT = 25;

/**
 * The highest page the Overview asks for. The server lists the last page for a page after it, but rejects a number
 * that it cannot read as an integer.
 */
const MAX_PAGE = Number.MAX_SAFE_INTEGER;

/** The keys of the query whose change keeps the page; the other keys change which items the list has, or their order. */
const KEYS_THAT_KEEP_THE_PAGE = [
    'selected',
    'columns',
    'page',
    'limit',
];

/**
 * The page and the number of items on each page, as the query of the route names them. Anything else is the first
 * page, with 25 items on each page. A page after the highest page that the server reads is this page.
 *
 * @private
 * @sw-package discovery
 */
export function parsePagination(query: LocationQuery): LayoutOverviewPagination {
    const page = Number(query.page);
    const limit = Number(query.limit);

    return {
        page: Number.isInteger(page) && page > 1 ? Math.min(page, MAX_PAGE) : 1,
        limit: LAYOUT_OVERVIEW_PAGE_LIMITS.includes(limit) ? limit : DEFAULT_PAGE_LIMIT,
    };
}

/**
 * The query of a page. The first page and the default number of items are no part of it, so the query stays short.
 *
 * @private
 * @sw-package discovery
 */
export function serializePagination({ page, limit }: LayoutOverviewPagination): LocationQueryRaw {
    return {
        page: page > 1 ? String(page) : undefined,
        limit: limit === DEFAULT_PAGE_LIMIT ? undefined : String(limit),
    };
}

/**
 * The changes of the query, together with the first page when they change the items of the list or their order:
 * a different search, sort order or filter starts at the first page.
 *
 * @private
 * @sw-package discovery
 */
export function withPageOfChange(changes: LocationQueryRaw): LocationQueryRaw {
    const keepsPage = Object.keys(changes).every((key) => KEYS_THAT_KEEP_THE_PAGE.includes(key));

    return keepsPage ? changes : { page: undefined, ...changes };
}
