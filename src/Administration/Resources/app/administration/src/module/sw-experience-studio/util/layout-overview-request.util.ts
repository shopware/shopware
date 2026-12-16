import type { LocationQuery } from 'vue-router';
import type { ContentSystemLayoutOverviewRequest } from 'src/core/service/api/content-system-layout-overview.api.service';
import { isLayoutOverviewId, parseFilter } from './layout-overview.util';
import type { LayoutOverviewSort, LayoutOverviewView } from './layout-overview.util';
import { parsePagination } from './layout-overview-pagination.util';

/**
 * The milliseconds the Overview waits after a change of the search text before it loads the list, so that typing a
 * word sends one request.
 *
 * @private
 * @sw-package discovery
 */
export const LAYOUT_OVERVIEW_SEARCH_DELAY = 300;

/** The longest search text the server accepts. */
const MAX_TERM_LENGTH = 255;

/**
 * The server ignores an id that names nothing, like the id of a workspace or a label that a user deleted. It rejects
 * a value that is no id, so a hand-edited query names nothing instead.
 */
function idOf(query: LocationQuery, key: string): string | null {
    const value = query[key];

    return isLayoutOverviewId(value) ? value : null;
}

/**
 * The request of the page that the query of the route names, in the view and the sort order that the Overview shows.
 * The list of a workspace or of a label has the items of all kinds, and the list of a label has no filter for labels. A
 * view of one kind has no filter for the kind, and Unused has none for unused items: the view sets them already.
 * `labelIds` is the label filter that the Overview shows, which is the one of the query until the labels are loaded.
 *
 * @private
 * @sw-package discovery
 */
export function getOverviewRequest(
    query: LocationQuery,
    view: LayoutOverviewView,
    sort: LayoutOverviewSort,
    labelIds: string[] = parseFilter(query).labels,
): ContentSystemLayoutOverviewRequest {
    const filter = parseFilter(query);
    const workspaceId = idOf(query, 'workspace');
    const labelId = workspaceId === null ? idOf(query, 'label') : null;
    const search = typeof query.search === 'string' ? query.search : '';

    return {
        view,
        workspaceId,
        labelId,
        term: search.slice(0, MAX_TERM_LENGTH),
        kinds: view === 'all' || view === 'unused' ? filter.kinds : [],
        statuses: filter.statuses,
        recent: filter.recent,
        unused: view !== 'unused' && filter.unused,
        inWorkspace: workspaceId === null && filter.inWorkspace,
        labelIds: labelId === null ? labelIds : [],
        sort: sort.field,
        direction: sort.direction,
        ...parsePagination(query),
        selectedId: idOf(query, 'selected'),
    };
}

/**
 * What decides which items a request lists: the selected item is not part of it, because the selection does not
 * change the list.
 *
 * @private
 * @sw-package discovery
 */
export function getOverviewRequestKey(request: ContentSystemLayoutOverviewRequest): string {
    return JSON.stringify({ ...request, selectedId: undefined, showSelected: undefined });
}

/**
 * Whether the only change between two requests is the search text, together with the first page that a different
 * search starts at.
 *
 * @private
 * @sw-package discovery
 */
export function isSearchChange(key: string, previousKey: string): boolean {
    const next = JSON.parse(key) as ContentSystemLayoutOverviewRequest;
    const previous = JSON.parse(previousKey) as ContentSystemLayoutOverviewRequest;
    const withoutSearch = (request: ContentSystemLayoutOverviewRequest) => JSON.stringify({ ...request, term: '', page: 1 });

    return next.term !== previous.term && withoutSearch(next) === withoutSearch(previous);
}
