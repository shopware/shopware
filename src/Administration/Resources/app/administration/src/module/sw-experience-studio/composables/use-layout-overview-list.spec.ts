/**
 * @sw-package discovery
 */
import { ref } from 'vue';
import type { LocationQuery } from 'vue-router';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';
import type { ContentSystemLayoutOverviewSavedView } from 'src/core/service/api/content-system-layout-overview-view.api.service';
import type { ContentSystemLayoutOverviewWorkspace } from 'src/core/service/api/content-system-layout-overview.api.service';
import { LAYOUT_OVERVIEW_COLUMNS } from '../util/layout-overview.util';
import type { LayoutOverviewView } from '../util/layout-overview.util';
import useLayoutOverviewList from './use-layout-overview-list';
import type { UseLayoutOverviewListOptions } from './use-layout-overview-list';

const WORKSPACE: ContentSystemLayoutOverviewWorkspace = {
    id: 'a'.repeat(32),
    name: 'Spring campaign',
    itemCount: 2,
    createdAt: '2026-11-01T09:00:00.000+00:00',
    createdBy: null,
};

const LABEL: ContentSystemLayoutLabel = { id: 'b'.repeat(32), name: 'Sale', color: 'red', itemCount: 3 };

const SAVED_VIEW: ContentSystemLayoutOverviewSavedView = {
    id: 'c'.repeat(32),
    name: 'Published products',
    shared: false,
    isOwner: true,
    state: {
        baseView: 'product',
        filter: { kinds: [], statuses: ['published'], recent: false, unused: false },
        sort: null,
        columns: null,
    },
    createdAt: '2026-11-01T09:00:00.000+00:00',
    updatedAt: null,
};

interface Setup {
    query?: LocationQuery;
    unusedCount?: number;
    isLoading?: boolean;
    workspaces?: ContentSystemLayoutOverviewWorkspace[];
    labels?: ContentSystemLayoutLabel[];
    savedViews?: ContentSystemLayoutOverviewSavedView[];
}

function createList({
    query = {},
    unusedCount = 0,
    isLoading = false,
    workspaces = [],
    labels = [],
    savedViews = [],
}: Setup = {}) {
    const options: UseLayoutOverviewListOptions = {
        query: ref(query),
        viewCounts: ref<Record<LayoutOverviewView, number>>({
            all: 6,
            product: 2,
            category: 2,
            landing_page: 2,
            unused: unusedCount,
        }),
        isLoading: ref(isLoading),
        workspaces: ref(workspaces),
        labels: ref(labels),
        hasLoadedLabels: ref(true),
        savedViews: ref(savedViews),
    };

    return { options, list: useLayoutOverviewList(options) };
}

describe('module/sw-experience-studio/composables/use-layout-overview-list', () => {
    /** @characterization */
    it('shows the view of the route', () => {
        expect(createList({ query: { view: 'product' } }).list.view.value).toBe('product');
        expect(createList({ query: { view: 'unused' }, unusedCount: 1 }).list.view.value).toBe('unused');
    });

    /** @characterization */
    it.each([
        ['no view', {}],
        ['an unknown view', { view: 'archive' }],
        ['the list of a workspace', { view: 'product', workspace: WORKSPACE.id }],
        ['the list of a label', { view: 'category', label: LABEL.id }],
    ])('shows All for %s', (_case, query: LocationQuery) => {
        expect(createList({ query }).list.view.value).toBe('all');
    });

    /**
     * A reload must not fall back to All before the server said which views the Overview has.
     * @characterization
     */
    it('keeps the view of the route while loading, and shows All once the view turns out to be unavailable', () => {
        const { options, list } = createList({ query: { view: 'unused' }, unusedCount: 0, isLoading: true });

        expect(list.view.value).toBe('unused');

        options.isLoading.value = false;

        expect(list.view.value).toBe('all');
    });

    /** @characterization */
    it('marks the view in the left panel', () => {
        expect(createList({ query: { view: 'category' } }).list.markedView.value).toBe('category');
    });

    /** @characterization */
    it.each([
        ['a workspace', { query: { workspace: WORKSPACE.id }, workspaces: [WORKSPACE] }],
        ['a label', { query: { label: LABEL.id }, labels: [LABEL] }],
        ['a saved view', { query: { view: 'product', savedView: SAVED_VIEW.id }, savedViews: [SAVED_VIEW] }],
    ])('marks no view in the left panel for the list of %s', (_case, setup: Setup) => {
        expect(createList(setup).list.markedView.value).toBeNull();
    });

    /** @characterization */
    it.each([
        [
            'All',
            {},
            [
                'kinds',
                'statuses',
                'labels',
                'recent',
                'unused',
            ],
        ],
        [
            'All with a workspace',
            { workspaces: [WORKSPACE] },
            [
                'kinds',
                'statuses',
                'labels',
                'recent',
                'unused',
                'inWorkspace',
            ],
        ],
        [
            'a view of one kind',
            { query: { view: 'product' } },
            [
                'statuses',
                'labels',
                'recent',
                'unused',
            ],
        ],
        [
            'Unused',
            { query: { view: 'unused' }, unusedCount: 1 },
            [
                'kinds',
                'statuses',
                'labels',
                'recent',
            ],
        ],
        [
            'the list of a workspace',
            { query: { workspace: WORKSPACE.id }, workspaces: [WORKSPACE] },
            [
                'kinds',
                'statuses',
                'labels',
                'recent',
                'unused',
            ],
        ],
        [
            'the list of a label',
            { query: { label: LABEL.id }, labels: [LABEL] },
            [
                'kinds',
                'statuses',
                'recent',
                'unused',
            ],
        ],
    ])('offers the filters that %s does not set already', (_case, setup: Setup, filters) => {
        expect(createList(setup).list.offeredFilters.value).toEqual(filters);
    });

    /**
     * The merchant can remove the filter also when no workspace exists any more.
     * @characterization
     */
    it('keeps offering the filter for workspaces while it is set', () => {
        const { list } = createList({ query: { inWorkspace: '1' } });

        expect(list.offeredFilters.value).toContain('inWorkspace');
        expect(list.filter.value.inWorkspace).toBe(true);
    });

    /** @characterization */
    it('offers all columns in All while a label and a workspace exist', () => {
        const { list } = createList({ labels: [LABEL], workspaces: [WORKSPACE] });

        expect(list.offeredColumns.value).toEqual(LAYOUT_OVERVIEW_COLUMNS);
    });

    /** @characterization */
    it('offers no column for the kind in a view of one kind', () => {
        const { list } = createList({ query: { view: 'landing_page' }, labels: [LABEL], workspaces: [WORKSPACE] });

        expect(list.offeredColumns.value).not.toContain('kind');
        expect(list.offeredColumns.value).toContain('labels');
    });

    /** @characterization */
    it('offers no column for labels while no label exists, and none for workspaces while no workspace exists', () => {
        const { list } = createList();

        expect(list.offeredColumns.value).toEqual([
            'status',
            'lastEdit',
            'usage',
            'kind',
            'created',
        ]);
    });

    /** @characterization */
    it('shows the selected columns that the list offers', () => {
        const { list } = createList({ query: { view: 'product', columns: 'kind,labels,created' }, labels: [LABEL] });

        expect(list.selectedColumns.value).toEqual([
            'kind',
            'labels',
            'created',
        ]);
        expect(list.tableColumns.value).toEqual([
            'labels',
            'created',
        ]);
    });

    /** @characterization */
    it.each([
        ['nothing', {}, false],
        ['a search', { search: 'spring' }, false],
        ['a selected item', { selected: 'd'.repeat(32) }, false],
        ['a page', { page: '2' }, false],
        ['a filter', { statuses: 'published' }, true],
        ['a sort order', { sort: 'name', direction: 'asc' }, true],
        ['the columns', { columns: 'status' }, true],
    ])('tells that a view is changed for %s: %s', (_case, query: LocationQuery, isChanged) => {
        expect(createList({ query }).list.isViewChanged.value).toBe(isChanged);
    });

    /** @characterization */
    it('tells that a saved view is changed only when the route differs from what it stores', () => {
        const { options, list } = createList({
            query: { savedView: SAVED_VIEW.id, view: 'product', statuses: 'published' },
            savedViews: [SAVED_VIEW],
        });

        expect(list.hasFilter.value).toBe(true);
        expect(list.isViewChanged.value).toBe(false);

        options.query.value = { ...options.query.value, sort: 'name' };

        expect(list.isViewChanged.value).toBe(true);
    });

    /**
     * A different list clears the selection, a search in the same list does not.
     * @characterization
     */
    it('names a different list for a different view, workspace or label, but not for a search', () => {
        const { options, list } = createList({ query: {} });
        const allKey = list.listKey.value;

        options.query.value = { search: 'spring', page: '2' };

        expect(list.listKey.value).toBe(allKey);

        options.query.value = { view: 'product' };
        const productKey = list.listKey.value;

        options.query.value = { workspace: WORKSPACE.id };
        const workspaceKey = list.listKey.value;

        options.query.value = { label: LABEL.id };
        const labelKey = list.listKey.value;

        expect(
            new Set([
                allKey,
                productKey,
                workspaceKey,
                labelKey,
            ]).size,
        ).toBe(4);
    });
});
