import type {
    ContentSystemLayoutOverviewItem,
    ContentSystemLayoutOverviewPage,
    ContentSystemLayoutOverviewRequest,
    ContentSystemLayoutOverviewWorkspace,
} from 'src/core/service/api/content-system-layout-overview.api.service';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';

/**
 * What the fake of the overview route lists from. The specs change it to show what a different user changed.
 *
 * @private
 * @sw-package discovery
 */
export interface OverviewServerState {
    items: ContentSystemLayoutOverviewItem[];
    workspaces: ContentSystemLayoutOverviewWorkspace[];
    labels?: ContentSystemLayoutLabel[];
}

type Item = ContentSystemLayoutOverviewItem;
type Request = ContentSystemLayoutOverviewRequest;

const KINDS = [
    'product',
    'category',
    'landing_page',
];

const STATUSES = [
    'published',
    'unpublished_changes',
];

const DAY = 24 * 60 * 60 * 1000;

function rank(value: string | null, order: string[]): number {
    const index = order.indexOf(value ?? '');

    return index < 0 ? order.length : index;
}

function compare(a: Item, b: Item, field: string): number {
    switch (field) {
        case 'kind':
            return rank(a.kind, KINDS) - rank(b.kind, KINDS);
        case 'status':
            return rank(a.status, STATUSES) - rank(b.status, STATUSES);
        case 'usage':
            return (a.usage ?? -1) - (b.usage ?? -1);
        case 'name':
            // The database sorts the numbers in names as text.
            return a.name.localeCompare(b.name, 'en');
        default:
            return Date.parse(a.lastEditedAt) - Date.parse(b.lastEditedAt);
    }
}

function isInWorkspace(item: Item, workspaceId?: string | null): boolean {
    return item.workspaces.some((workspace) => workspaceId === undefined || workspace.id === workspaceId);
}

/** The items of the workspace, the label or the view, in this order, and the view that the order of the list uses. */
function scope(state: OverviewServerState, request: Request): { items: Item[]; view: string } {
    if (state.workspaces.some((workspace) => workspace.id === request.workspaceId)) {
        return { items: state.items.filter((item) => isInWorkspace(item, request.workspaceId)), view: 'all' };
    }

    const label = (state.labels ?? []).find((candidate) => candidate.id === request.labelId);
    if (label) {
        return { items: state.items.filter((item) => item.labelIds.includes(label.id)), view: 'all' };
    }

    const view = request.view ?? 'all';
    const inView = (item: Item) => view === 'all' || (view === 'unused' ? item.unused : item.kind === view);

    return { items: state.items.filter(inView), view };
}

function filter(items: Item[], state: OverviewServerState, request: Request): Item[] {
    const labels = (state.labels ?? []).filter((label) => request.labelIds?.includes(label.id));
    const editedSince = Date.now() - 7 * DAY;
    const checks: ((item: Item) => boolean)[] = [
        (item) => !request.kinds?.length || (item.kind !== null && request.kinds.includes(item.kind)),
        (item) => !request.statuses?.length || request.statuses.includes(item.status),
        (item) => !request.recent || Date.parse(item.lastEditedAt) >= editedSince,
        (item) => !request.unused || item.unused,
        (item) => !request.inWorkspace || isInWorkspace(item),
        (item) => labels.length === 0 || labels.some((label) => item.labelIds.includes(label.id)),
    ];

    return items.filter((item) => checks.every((check) => check(item)));
}

function search(items: Item[], request: Request, view: string): Item[] {
    const term = (request.term ?? '').trim().toLowerCase();
    const field = request.sort ?? 'lastEdit';
    const defaultDirection = view === 'unused' ? 'asc' : 'desc';
    const direction = request.sort ? (request.direction ?? 'asc') : defaultDirection;
    const factor = direction === 'asc' ? 1 : -1;

    return items
        .filter((item) => item.name.toLowerCase().includes(term))
        .sort((a, b) => factor * compare(a, b, field) || compare(a, b, 'name'));
}

function pageOf(found: Item[], request: Request, selectedIndex: number): number {
    const limit = request.limit ?? 25;

    if (request.showSelected && selectedIndex >= 0) {
        return Math.floor(selectedIndex / limit) + 1;
    }

    return Math.min(request.page ?? 1, Math.max(1, Math.ceil(found.length / limit)));
}

/**
 * The page that the overview route answers for a request. It is a stand-in for the server in the flows of several
 * steps of the Overview page, such as a change of an item and the list that follows it, and lists roughly like the SQL
 * of `LayoutOverviewStatement`. It is no reference for the listing rules: which items a view, a workspace, a label, a
 * filter, a search, a sort order or a page lists is verified by the PHP tests of the server, such as
 * `LayoutOverviewListingTest`. A spec of the page about such a rule checks the request that the page sends and what it
 * shows of the answer, not what this stand-in lists.
 */
function answerOverview(state: OverviewServerState, request: Request = {}): ContentSystemLayoutOverviewPage {
    const { items, view } = scope(state, request);
    const listed = filter(items, state, request);
    const found = search(listed, request, view);
    const limit = request.limit ?? 25;
    const selectedIndex = found.findIndex((item) => item.id === request.selectedId);
    const page = pageOf(found, request, selectedIndex);
    const count = (check: (item: Item) => boolean) => state.items.filter(check).length;
    const defaultOf = (kind: string) => state.items.find((item) => item.default && item.kind === kind)?.id ?? null;

    return {
        items: found.slice((page - 1) * limit, page * limit),
        total: found.length,
        totalWithoutSearch: listed.length,
        page,
        selected: found[selectedIndex] ?? null,
        views: {
            all: state.items.length,
            product: count((item) => item.kind === 'product'),
            category: count((item) => item.kind === 'category'),
            landing_page: count((item) => item.kind === 'landing_page'),
            unused: count((item) => item.unused),
        },
        defaults: { product: defaultOf('product'), category: defaultOf('category') },
        // Each answer brings its own list, as the JSON of a response does.
        workspaces: [...state.workspaces],
    };
}

/**
 * A `getOverview` of the overview service that answers each request from the current state, as a stand-in for the
 * server in the flows of several steps. The PHP tests of the server verify the listing rules, see `answerOverview`.
 *
 * @private
 * @sw-package discovery
 */
export function createGetOverview(state: OverviewServerState | (() => OverviewServerState)) {
    return jest.fn((request?: Request) => {
        return Promise.resolve(answerOverview(typeof state === 'function' ? state() : state, request));
    });
}

/**
 * The search loads the list at once instead of after the merchant stopped typing. The Jest setup replaces `debounce`
 * with a function that has no `cancel`, which the Overview calls.
 *
 * @private
 * @sw-package discovery
 */
export function loadSearchAtOnce(): void {
    jest.spyOn(Shopware.Utils, 'debounce').mockImplementation(((callback: () => void) => {
        return Object.assign(() => callback(), { cancel: () => undefined });
    }) as never);
}

/**
 * The search waits until the merchant stopped typing, as in the Administration. The Jest setup maps `lodash-es/debounce`
 * to its replacement for `jest.requireActual` too, so this waits with a timer of its own.
 *
 * @private
 * @sw-package discovery
 */
export function waitForTyping(): void {
    jest.spyOn(Shopware.Utils, 'debounce').mockImplementation(((callback: () => void, wait: number) => {
        let timer: ReturnType<typeof setTimeout> | undefined;
        const cancel = () => clearTimeout(timer);

        return Object.assign(
            () => {
                cancel();
                timer = setTimeout(callback, wait);
            },
            { cancel },
        );
    }) as never);
}
