import { reactive } from 'vue';
import type { LocationQueryRaw } from 'vue-router';
import useNotification from 'src/app/composables/use-notification';
import type { ContentSystemLayoutOverviewSavedView } from 'src/core/service/api/content-system-layout-overview-view.api.service';
import type {
    ContentSystemLayoutCopyResponse,
    ContentSystemLayoutOverviewItem,
    ContentSystemLayoutOverviewPage,
} from 'src/core/service/api/content-system-layout-overview.api.service';
import template from './sw-experience-studio-overview.html.twig';
import './sw-experience-studio-overview.scss';
import useLayoutOverviewDisplayMode from '../../composables/use-layout-overview-display-mode';
import useLayoutOverviewLabels from '../../composables/use-layout-overview-labels';
import useLayoutOverviewList from '../../composables/use-layout-overview-list';
import useLayoutOverviewPage from '../../composables/use-layout-overview-page';
import useLayoutOverviewRoute from '../../composables/use-layout-overview-route';
import useLayoutOverviewSavedViews from '../../composables/use-layout-overview-saved-views';
import useLayoutOverviewSelection, {
    LAYOUT_OVERVIEW_SELECTION_LIMIT,
} from '../../composables/use-layout-overview-selection';
import { getAvailableViews, isLayoutOverviewView, serializeFilter } from '../../util/layout-overview.util';
import type {
    LayoutOverviewColumn,
    LayoutOverviewFilter,
    LayoutOverviewSortDirection,
    LayoutOverviewSortField,
    LayoutOverviewView,
} from '../../util/layout-overview.util';
import { getNextDirection, serializeColumns } from '../../util/layout-overview-column.util';
import { applyItemLabelChange } from '../../util/layout-overview-label.util';
import { getCopiedMessage, getTranslate } from '../../util/layout-overview-item.util';
import { LAYOUT_OVERVIEW_ERROR, getLayoutOverviewErrorCode } from '../../util/layout-overview-error.util';
import type { LayoutItemLabelChange } from '../../util/layout-overview-label.util';
import { LAYOUT_OVERVIEW_PAGE_LIMITS, serializePagination } from '../../util/layout-overview-pagination.util';
import type { LayoutOverviewPagination } from '../../util/layout-overview-pagination.util';
import {
    LAYOUT_OVERVIEW_SEARCH_DELAY,
    getOverviewRequestKey,
    isSearchChange,
} from '../../util/layout-overview-request.util';
import { getQueryFromSavedViewState } from '../../util/layout-overview-saved-view.util';

type Item = ContentSystemLayoutOverviewItem;
type SavedView = ContentSystemLayoutOverviewSavedView;

interface ViewEntry {
    view: LayoutOverviewView;
    label: string;
    icon: string;
    count: number;
}

/** The grid or the table, which puts the focus on an item. */
interface ItemList {
    focusItem: (itemId: string) => void;
}

const VIEW_ICONS: Record<LayoutOverviewView, string> = {
    all: 'regular-layout',
    product: 'regular-products',
    category: 'regular-sitemap',
    landing_page: 'regular-file-text',
    unused: 'regular-eye-slash',
};

/**
 * The Overview of the Experience Studio: every layout as one item, in views, as a grid or a table, with the details
 * of the selected item next to the list.
 *
 * The page puts the parts together. The query of its route holds the state of the list, see `useLayoutOverviewRoute`
 * and `useLayoutOverviewList`, and the page loads the page of the list that the route names, see
 * `useLayoutOverviewPage`. The parts show this state and emit each change, which the page turns into a change of the
 * route: the left panel, the header, the toolbar, the grid or the table, and the details.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['acl'],

    setup() {
        const overviewRoute = useLayoutOverviewRoute();
        const page = useLayoutOverviewPage();
        const labels = useLayoutOverviewLabels();
        const savedViews = useLayoutOverviewSavedViews();
        const list = useLayoutOverviewList({
            query: overviewRoute.query,
            viewCounts: page.viewCounts,
            isLoading: page.isLoading,
            workspaces: page.workspaces,
            labels: labels.labels,
            hasLoadedLabels: labels.hasLoadedLabels,
            savedViews: savedViews.savedViews,
        });

        return {
            overviewRoute: reactive(overviewRoute),
            page: reactive(page),
            list: reactive(list),
            selection: reactive(useLayoutOverviewSelection()),
            ...labels,
            ...savedViews,
            ...useLayoutOverviewDisplayMode(),
        };
    },

    data() {
        return {
            /** The request whose page the list shows or loads. */
            loadedRequestKey: '',
            /** The request of the list that the Overview shows, with the page the server listed. */
            shownRequestKey: '',
            debouncedLoadPage: null as ReturnType<typeof Shopware.Utils.debounce> | null,
            isSaveViewModalOpen: false,
            isCreateModalOpen: false,
            pageLimits: LAYOUT_OVERVIEW_PAGE_LIMITS,
            /** The items the Overview copies. */
            copyingItemIds: [] as string[],
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(),
        };
    },

    computed: {
        heading(): string {
            return (
                this.list.activeWorkspace?.name ??
                this.list.activeLabel?.name ??
                this.list.activeSavedView?.name ??
                this.getViewLabel(this.list.view)
            );
        },

        viewEntries(): ViewEntry[] {
            return getAvailableViews(this.page.viewCounts).map((view) => ({
                view,
                label: this.getViewLabel(view),
                icon: VIEW_ICONS[view],
                count: this.page.viewCounts[view],
            }));
        },

        /**
         * The number next to the heading: the items of the view, of the workspace or of the label. The filters of a
         * saved view belong to it, so its number is the one of the items it lists. The search changes neither.
         */
        viewItemCount(): number {
            if (this.list.activeSavedView !== null) {
                return this.page.totalWithoutSearch;
            }

            return (
                this.list.activeWorkspace?.itemCount ??
                this.list.activeLabel?.itemCount ??
                this.page.viewCounts[this.list.view]
            );
        },

        /** The selected item, also when it is on a different page; none when the list does not have it. */
        selectedItem(): ContentSystemLayoutOverviewItem | null {
            const selectedId = this.list.selectedId;
            const selected = this.page.selectedResult?.id === selectedId ? this.page.selectedResult : null;

            return this.page.items.find((item) => item.id === selectedId) ?? selected;
        },

        /**
         * Whether the route names a label that does not exist, for example one that the merchant deleted or that an old
         * link names. The server ignores it, so the list is not the one of a label.
         */
        hasUnknownLabel(): boolean {
            return this.hasLoadedLabels && this.list.request.labelId !== null && this.list.activeLabel === null;
        },

        /** An empty workspace or label is not an empty shop, so each has its own words. */
        emptySnippet(): 'empty' | 'empty.workspace' | 'empty.label' {
            if (this.list.activeWorkspace !== null) {
                return 'empty.workspace';
            }

            return this.list.activeLabel === null ? 'empty' : 'empty.label';
        },

        showSearchAllItems(): boolean {
            // The list of a workspace, of a label or of a saved view is not All, also when its view is.
            const isAllItems = this.list.markedView === 'all';

            return !this.page.isLoading && this.page.total === 0 && this.list.search !== '' && !isAllItems;
        },

        createLabel(): string {
            const kind = this.list.createKind;

            return this.$t(
                `sw-experience-studio.overview.create.action.${kind === 'landing_page' ? 'landingPage' : (kind ?? 'any')}`,
            );
        },

        allowCreate(): boolean {
            // A new item of a workspace is only in this workspace, which the content system cannot store yet.
            return this.acl.can('experience_studio.creator') && this.list.activeWorkspace === null;
        },

        allowEdit(): boolean {
            return this.acl.can('experience_studio.editor');
        },

        /** A new default changes each product or category without a template of its own, so it is a system setting. */
        allowChangeDefault(): boolean {
            return this.allowEdit && this.acl.can('system.system_config');
        },

        /**
         * The assignments of a template list its products or categories, so only a user who can read them changes
         * them. A different user sees only their number. The roles of the Experience Studio grant the read privileges,
         * so only a role put together without them lacks it.
         */
        allowAssign(): boolean {
            const kind = this.selectedItem?.kind;

            return this.allowEdit && (kind === 'product' || kind === 'category') && this.acl.can(`${kind}:read`);
        },

        allowDelete(): boolean {
            return this.acl.can('experience_studio.deleter');
        },

        /**
         * Each item has the menu in the grid, the table and the details when the merchant may use one of its actions.
         */
        hasItemActions(): boolean {
            return this.allowEdit || this.allowCreate || this.allowDelete;
        },
    },

    watch: {
        /**
         * The page loads again when the route names a different one. A different search text waits until the
         * merchant stops typing.
         */
        'list.requestKey'(key: string, previousKey: string): void {
            if (!this.overviewRoute.isShown() || key === this.loadedRequestKey) {
                return;
            }

            if (isSearchChange(key, previousKey)) {
                this.debouncedLoadPage?.();

                return;
            }

            this.debouncedLoadPage?.cancel();
            void this.loadPage();
        },

        // A different list starts without a selection; a search, a filter, a sort order or a page keeps it.
        'list.listKey'(): void {
            this.selection.clearChecked();
        },

        'list.activeSavedView.id'(): void {
            this.selection.clearChecked();
        },

        // The route drops a label that does not exist, so the filters it shows are the ones the request applies.
        hasUnknownLabel(isUnknown: boolean): void {
            if (isUnknown) {
                void this.overviewRoute.updateQuery({ label: undefined }, false);
            }
        },
    },

    created() {
        this.debouncedLoadPage = Shopware.Utils.debounce(() => {
            void this.loadPage();
        }, LAYOUT_OVERVIEW_SEARCH_DELAY);

        void this.createdComponent();
    },

    beforeUnmount() {
        this.debouncedLoadPage?.cancel();
    },

    methods: {
        async createdComponent(): Promise<void> {
            await Promise.all([
                this.loadSavedViews(),
                this.loadDisplayMode(),
                this.loadItems(),
            ]);
        },

        /** Loads the page and the labels again, for example after the merchant changed an item. */
        async loadItems(showLoader = true): Promise<void> {
            await Promise.all([
                this.loadPage(showLoader),
                this.loadLabels(),
            ]);
        },

        /**
         * Loads the page that the route names. With `revealedId`, the page is the one with this item, which then is
         * the selected item, when the list has it. When the server lists a different page, this one or the last one,
         * the route names it without loading it again. The selected items keep their place in the selection, with the
         * values of the page.
         */
        loadPage(showLoader = false, revealedId: string | null = null): Promise<void> {
            const request =
                revealedId === null
                    ? this.list.request
                    : { ...this.list.request, selectedId: revealedId, showSelected: true };
            const requestKey = this.list.requestKey;

            this.loadedRequestKey = requestKey;

            return this.page.load(request, {
                showLoader,
                onLoaded: async (result) => {
                    this.selection.updateChecked((checked) => {
                        return result.items.find((item) => item.id === checked.id) ?? checked;
                    });

                    if (await this.leaveUnknownWorkspace(result, request.workspaceId)) {
                        return;
                    }

                    await this.leaveUnavailableView(result);
                    await this.followPage(result, revealedId, requestKey);
                    this.showListFromTop(getOverviewRequestKey({ ...request, page: result.page }));
                },
            });
        },

        /**
         * A workspace that the answer does not list does not exist, for example one that a different user deleted or
         * that an old link names. The server ignores it, so the route drops it too, and the filters the Overview shows
         * are the ones the request applies. Tells whether the route changed.
         */
        async leaveUnknownWorkspace(
            result: ContentSystemLayoutOverviewPage,
            workspaceId: string | null | undefined,
        ): Promise<boolean> {
            const isUnknown =
                typeof workspaceId === 'string' && !result.workspaces.some((workspace) => workspace.id === workspaceId);

            if (!isUnknown || this.list.request.workspaceId !== workspaceId) {
                return false;
            }

            await this.overviewRoute.updateQuery({ workspace: undefined }, false);

            return true;
        },

        /**
         * Unused is a view only while an item is unused. When the route names Unused without one, the Overview shows
         * All, and the route names All too, so the list does not change to Unused as soon as an item is unused again.
         * A workspace, a label and a saved view keep the query that names them.
         */
        async leaveUnavailableView(result: ContentSystemLayoutOverviewPage): Promise<void> {
            const { query } = this.overviewRoute;
            const isOtherList = ['workspace', 'label', 'savedView'].some((key) => typeof query[key] === 'string');

            if (isOtherList || !isLayoutOverviewView(query.view) || getAvailableViews(result.views).includes(query.view)) {
                return;
            }

            await this.overviewRoute.updateQuery({ view: undefined }, false);
        },

        /**
         * Names the page the server listed in the route, when it is not the one the route asked for, and selects the
         * revealed item. The route may name a different list by now, for example a search the merchant typed in the
         * meantime or the editor: the page of this response is not the page of that list, so the route stays.
         */
        async followPage(
            result: ContentSystemLayoutOverviewPage,
            revealedId: string | null,
            requestKey: string,
        ): Promise<void> {
            if (!this.overviewRoute.isShown() || this.list.requestKey !== requestKey) {
                return;
            }

            const isRevealed = revealedId !== null && result.selected?.id === revealedId;

            if (!isRevealed && result.page === this.list.pagination.page) {
                return;
            }

            this.loadedRequestKey = getOverviewRequestKey({ ...this.list.request, page: result.page });
            await this.overviewRoute.updateQuery(
                {
                    ...serializePagination({ page: result.page, limit: this.list.pagination.limit }),
                    ...(isRevealed ? { selected: revealedId } : {}),
                },
                false,
            );
        },

        /**
         * A list with different items starts at the top: a different view, workspace, label, search, filter, sort order
         * or page. The same list loaded again, for example after a change of its items, keeps its place.
         */
        showListFromTop(shownRequestKey: string): void {
            if (shownRequestKey === this.shownRequestKey) {
                return;
            }

            this.shownRequestKey = shownRequestKey;

            const listElement = this.$refs.listElement as HTMLElement | undefined;

            if (listElement) {
                listElement.scrollTop = 0;
            }
        },

        /**
         * A different page adds a step to the browser history, and the list shows the page from its start, see
         * `showListFromTop`. The pagination names the last page by itself when the list gets shorter: the route names
         * the page that the server listed then already, see `followPage`, so this page adds no step.
         */
        async onPageChange(pagination: LayoutOverviewPagination): Promise<void> {
            if (pagination.page === this.page.loadedPage && pagination.limit === this.list.pagination.limit) {
                return;
            }

            await this.overviewRoute.updateQuery(serializePagination(pagination), true);
        },

        selectView(view: LayoutOverviewView): Promise<unknown> {
            if (view === this.list.markedView) {
                return Promise.resolve();
            }

            return this.overviewRoute.openList(view === 'all' ? {} : { view });
        },

        selectSavedView(view: SavedView): Promise<unknown> {
            return this.overviewRoute.openList({ ...getQueryFromSavedViewState(view.state), savedView: view.id });
        },

        /** A new saved view is the view the Overview shows from then on. */
        async onSavedViewSaved(view: SavedView): Promise<void> {
            const isNew = this.isSaveViewModalOpen;

            this.isSaveViewModalOpen = false;
            await this.loadSavedViews();

            if (isNew) {
                await this.selectSavedView(view);
            }
        },

        async onSavedViewDeleted(view: SavedView): Promise<void> {
            const wasShown = this.list.activeSavedView?.id === view.id;

            await this.loadSavedViews();

            if (wasShown) {
                await this.overviewRoute.openList({});
            }
        },

        selectLabel(labelId: string): Promise<unknown> {
            if (labelId === this.list.activeLabel?.id) {
                return Promise.resolve();
            }

            return this.overviewRoute.openList({ label: labelId });
        },

        selectWorkspace(workspaceId: string): Promise<unknown> {
            if (workspaceId === this.list.activeWorkspace?.id) {
                return Promise.resolve();
            }

            return this.overviewRoute.openList({ workspace: workspaceId });
        },

        /**
         * After the merchant created a workspace or added items to one, the Overview shows the list of this
         * workspace; the editor does not open.
         */
        async showChangedWorkspace(workspaceId: string): Promise<void> {
            await this.loadItems(false);
            await this.selectWorkspace(workspaceId);
        },

        /** When the Overview shows the list of the deleted workspace, it shows all items instead. */
        async onWorkspaceDeleted(workspaceId: string): Promise<void> {
            if (this.list.activeWorkspace?.id === workspaceId) {
                await this.overviewRoute.openList({});

                return;
            }

            await this.loadItems(false);
        },

        onSearch(search: string): Promise<unknown> {
            return this.overviewRoute.updateQuery({ search: search.trim() === '' ? undefined : search }, false);
        },

        searchAllItems(): Promise<unknown> {
            return this.overviewRoute.openList({ search: this.list.search });
        },

        /** A different sort order adds a step to the browser history, so the back button reverses it. */
        sortBy(field: LayoutOverviewSortField, direction?: LayoutOverviewSortDirection): Promise<unknown> {
            return this.overviewRoute.updateQuery(
                { sort: field, direction: direction ?? getNextDirection(this.list.sort, field) },
                true,
            );
        },

        /** A change of a filter adds a step to the browser history, so the back button reverses it. */
        changeFilter(filter: LayoutOverviewFilter): Promise<unknown> {
            return this.overviewRoute.updateQuery(serializeFilter(filter), true);
        },

        /** The columns are no step of the browser history. The name column is not among them and always stays. */
        changeColumns(columns: LayoutOverviewColumn[]): Promise<unknown> {
            return this.overviewRoute.updateQuery({ columns: serializeColumns(columns) }, false);
        },

        /** Removes the filters, the sort order and the columns the merchant set; the view and the search stay. */
        resetView(): Promise<unknown> {
            const savedView = this.list.activeSavedView;

            if (savedView !== null) {
                return this.overviewRoute.updateQuery(getQueryFromSavedViewState(savedView.state), true);
            }

            const query: LocationQueryRaw = {
                ...serializeFilter({
                    kinds: [],
                    statuses: [],
                    recent: false,
                    unused: false,
                    inWorkspace: false,
                    labels: [],
                }),
                sort: undefined,
                direction: undefined,
                columns: undefined,
            };

            return this.overviewRoute.updateQuery(query, true);
        },

        /** With `focusDetails`, the keyboard selected the item, and the focus goes to the heading of its details. */
        async selectItem(item: Item, focusDetails = false): Promise<void> {
            await this.overviewRoute.updateQuery({ selected: item.id }, false);

            if (focusDetails) {
                await this.$nextTick();
                (this.$refs.details as { focusHeading?: () => void } | undefined)?.focusHeading?.();
            }
        },

        closeDetails(): Promise<unknown> {
            return this.overviewRoute.updateQuery({ selected: undefined }, false);
        },

        /** Closes the details and puts the focus on the item they were about, when the page shows it. */
        async closeDetailsWithFocus(): Promise<void> {
            const item = this.selectedItem;

            await this.closeDetails();

            if (item !== null) {
                (this.$refs.items as ItemList | undefined)?.focusItem(item.id);
            }
        },

        /** From the list of a workspace, the editor opens the canvas of this workspace. */
        openInEditor(item: Pick<Item, 'id'>): Promise<unknown> {
            const workspace = this.list.activeWorkspace;

            if (workspace !== null) {
                return this.overviewRoute.openWorkspace(workspace.id);
            }

            return this.overviewRoute.openLayout(item.id);
        },

        /** A new item opens in the editor at once. */
        onItemCreated(id: string): Promise<unknown> {
            this.isCreateModalOpen = false;

            return this.openInEditor({ id });
        },

        /** Whether a template is the default of the kind of the item for all sales channels. */
        hasDefaultOfKind(item: Item): boolean {
            return item.kind !== null && Boolean(this.page.defaults[item.kind]);
        },

        /**
         * Copies the item with the menu of a row, a card or the details. The Overview copies it, not the menu, so the
         * copy is listed also when the merchant closes the details while it runs.
         */
        async copyItem(item: Item): Promise<void> {
            if (this.copyingItemIds.includes(item.id)) {
                return;
            }

            this.copyingItemIds = [
                ...this.copyingItemIds,
                item.id,
            ];
            let copy: ContentSystemLayoutCopyResponse;

            try {
                copy = await Shopware.Service('contentSystemLayoutOverviewService').copy(item.id);
            } catch (error) {
                this.onCopyFailed(item, getLayoutOverviewErrorCode(error));

                return;
            } finally {
                this.copyingItemIds = this.copyingItemIds.filter((id) => id !== item.id);
            }

            useNotification().createNotificationSuccess({ message: getCopiedMessage(getTranslate(this), copy, item) });
            await this.showCopiedItem(copy.id);
        },

        /** A different user deleted the item: the Overview warns, as for its other actions, and shows the list. */
        onCopyFailed(item: Item, code: string | null): void {
            const names = { name: item.name };

            if (code === LAYOUT_OVERVIEW_ERROR.layoutNotFound) {
                useNotification().createNotificationWarning({
                    message: this.$t('sw-experience-studio.overview.itemMenu.notFound', names),
                });
                void this.loadItems(false);

                return;
            }

            useNotification().createNotificationError({
                message: this.$t('sw-experience-studio.overview.itemMenu.copyFailed', names),
            });
        },

        /** The list shows the page with the copy, and the details show it, when the current list has it. */
        async showCopiedItem(copyId: string): Promise<void> {
            await Promise.all([
                this.loadPage(false, copyId),
                this.loadLabels(),
            ]);
        },

        /**
         * After a change of items, the list shows the current items. An item that does not exist any more leaves the
         * selection, so a following action does not fail for it again.
         */
        async showChangedItems(missingIds: string[] = []): Promise<void> {
            this.selection.removeChecked(missingIds);
            await this.loadItems(false);
        },

        /** The details of a deleted item close, and the list shows the current items. */
        async showDeletedItem(itemId: string): Promise<void> {
            if (this.selectedItem?.id === itemId) {
                await this.closeDetails();
            }

            this.selection.removeChecked([itemId]);
            await this.loadItems(false);
        },

        /**
         * The items that the Overview holds show a change of their labels at once, also the selected items of other
         * pages. When the list is the one of the label or is filtered by it, the change can add items to the list or
         * remove them, so the page loads again.
         */
        changeItemLabels(change: LayoutItemLabelChange): void {
            const apply = (item: Item) => applyItemLabelChange(item, change);

            this.page.updateItems(apply);
            this.selection.updateChecked(apply);

            const { labelId, labelIds = [] } = this.list.request;

            if (labelId === change.labelId || labelIds.includes(change.labelId)) {
                void this.loadPage();
            }
        },

        checkItem(item: Item, checked: boolean): void {
            if (!this.selection.setChecked(item, checked)) {
                this.notifySelectionLimit();
            }
        },

        checkPage(checked: boolean): void {
            if (!this.selection.setAllChecked(this.page.items, checked)) {
                this.notifySelectionLimit();
            }
        },

        /** The selection has the most items it can have, so an item the merchant selected stays unselected. */
        notifySelectionLimit(): void {
            useNotification().createNotificationInfo({
                message: this.$t('sw-experience-studio.overview.bulk.limitReached', {
                    count: LAYOUT_OVERVIEW_SELECTION_LIMIT,
                }),
            });
        },

        getViewLabel(view: LayoutOverviewView): string {
            return this.$t(`sw-experience-studio.overview.view.${view === 'landing_page' ? 'landingPage' : view}`);
        },
    },
});
