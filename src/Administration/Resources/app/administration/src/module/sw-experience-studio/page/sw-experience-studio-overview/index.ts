import type { LocationQuery, LocationQueryRaw } from 'vue-router';
import type {
    ContentSystemLayoutOverviewItem,
    ContentSystemLayoutOverviewKind,
    ContentSystemLayoutOverviewStatus,
} from 'src/core/service/api/content-system-layout-overview.api.service';
import MtSegmentedControl from '@shopware-ag/meteor-component-library/dist/esm/MtSegmentedControl';
import type { SegmentedControlActionsProp } from '@shopware-ag/meteor-component-library/dist/esm/MtSegmentedControl';
import template from './sw-experience-studio-overview.html.twig';
import './sw-experience-studio-overview.scss';
import { getExperienceStudioShellStore } from '../../store/experience-studio-shell.store';
import {
    LAYOUT_OVERVIEW_SORT_FIELDS,
    countByView,
    filterByView,
    getAvailableViews,
    getDefaultSort,
    isLayoutOverviewSortField,
    isLayoutOverviewView,
    listItems,
} from '../../util/layout-overview.util';
import type {
    LayoutOverviewSort,
    LayoutOverviewSortDirection,
    LayoutOverviewSortField,
    LayoutOverviewView,
} from '../../util/layout-overview.util';

type DisplayMode = 'grid' | 'table';

interface ViewEntry {
    view: LayoutOverviewView;
    label: string;
    icon: string;
    count: number;
}

const DISPLAY_MODE_CONFIG_KEY = 'experience-studio.overview.displayMode';

const VIEW_ICONS: Record<LayoutOverviewView, string> = {
    all: 'regular-layout',
    product: 'regular-products',
    category: 'regular-sitemap',
    landing_page: 'regular-file-text',
    unused: 'regular-eye-slash',
};

const KIND_SNIPPETS: Record<ContentSystemLayoutOverviewKind, string> = {
    product: 'sw-experience-studio.overview.kind.product',
    category: 'sw-experience-studio.overview.kind.category',
    landing_page: 'sw-experience-studio.overview.kind.landingPage',
};

const STATUS_SNIPPETS: Record<ContentSystemLayoutOverviewStatus, string> = {
    published: 'sw-experience-studio.overview.status.published',
    unpublished_changes: 'sw-experience-studio.overview.status.unpublishedChanges',
};

function queryValue(query: LocationQuery, key: string): string {
    const value = query[key];

    return typeof value === 'string' ? value : '';
}

/**
 * The Overview of the Experience Studio: every layout as one item, in views, as a grid or a table, with the details
 * of the selected item next to the list. The view, the search, the sort order and the selection live in the query of
 * the route, so the back button and a reload show the same list again.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    // The Administration registers no segmented control, so the page brings the one of Meteor itself.
    components: { 'mt-segmented-control': MtSegmentedControl },

    inject: ['acl'],

    data() {
        return {
            items: [] as ContentSystemLayoutOverviewItem[],
            isLoading: true,
            hasLoadError: false,
            displayMode: 'grid' as DisplayMode,
            isCreateModalOpen: false,
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(),
        };
    },

    computed: {
        view(): LayoutOverviewView {
            const view = queryValue(this.$route.query, 'view');

            if (!isLayoutOverviewView(view)) {
                return 'all';
            }

            // Until the items are loaded, the view of the route stays: a reload must not fall back to All.
            return this.isLoading || getAvailableViews(this.items).includes(view) ? view : 'all';
        },

        search(): string {
            return queryValue(this.$route.query, 'search');
        },

        sort(): LayoutOverviewSort {
            const field = queryValue(this.$route.query, 'sort');
            const direction = queryValue(this.$route.query, 'direction');

            if (!isLayoutOverviewSortField(field)) {
                return getDefaultSort(this.view);
            }

            return { field, direction: direction === 'asc' ? 'asc' : 'desc' };
        },

        viewEntries(): ViewEntry[] {
            const counts = countByView(this.items);

            return getAvailableViews(this.items).map((view) => ({
                view,
                label: this.getViewLabel(view),
                icon: VIEW_ICONS[view],
                count: counts[view],
            }));
        },

        viewItemCount(): number {
            return filterByView(this.items, this.view).length;
        },

        listedItems(): ContentSystemLayoutOverviewItem[] {
            return listItems(this.items, { view: this.view, search: this.search, sort: this.sort });
        },

        selectedItem(): ContentSystemLayoutOverviewItem | null {
            const selectedId = queryValue(this.$route.query, 'selected');

            return this.listedItems.find((item) => item.id === selectedId) ?? null;
        },

        showSearchAllItems(): boolean {
            return !this.isLoading && this.listedItems.length === 0 && this.search !== '' && this.view !== 'all';
        },

        sortFieldOptions(): { value: LayoutOverviewSortField; label: string }[] {
            return LAYOUT_OVERVIEW_SORT_FIELDS.map((field) => ({
                value: field,
                label: this.$t(`sw-experience-studio.overview.sort.${field}`),
            }));
        },

        tableColumns(): LayoutOverviewSortField[] {
            // The name column comes first; the kind column is left out in the view of one kind.
            return (
                [
                    'status',
                    'lastEdit',
                    'usage',
                    'kind',
                ] as LayoutOverviewSortField[]
            ).filter((column) => {
                return column !== 'kind' || this.view === 'all' || this.view === 'unused';
            });
        },

        displayModeActions(): SegmentedControlActionsProp {
            return (['grid', 'table'] as DisplayMode[]).map((displayMode) => ({
                id: displayMode,
                iconName: displayMode === 'grid' ? 'regular-view-grid' : 'regular-list',
                isPressed: this.displayMode === displayMode,
                minSquare: true,
                onClick: () => {
                    void this.setDisplayMode(displayMode);
                },
            }));
        },

        /** The kind of a new item: the one of the current view, or none when the merchant has to select it. */
        createKind(): ContentSystemLayoutOverviewKind | null {
            return this.view === 'all' || this.view === 'unused' ? null : this.view;
        },

        createLabel(): string {
            return this.$t(
                `sw-experience-studio.overview.create.action.${
                    this.createKind === 'landing_page' ? 'landingPage' : (this.createKind ?? 'any')
                }`,
            );
        },

        allowCreate(): boolean {
            return this.acl.can('experience_studio.creator');
        },

        dateFilter() {
            return Shopware.Filter.getByName('date');
        },
    },

    watch: {
        view(): void {
            // The numbers are the ones of the moment the list loads, so each view loads them again.
            void this.loadItems(false);
        },

        '$route.query': {
            handler(query: LocationQuery): void {
                // The route changes before this page is gone: the query of the editor is not the state of the Overview.
                if (this.$route.name !== 'sw.experience.studio.index') {
                    return;
                }

                getExperienceStudioShellStore().rememberOverviewQuery(query);
            },
            immediate: true,
        },
    },

    created() {
        void this.createdComponent();
    },

    methods: {
        async createdComponent(): Promise<void> {
            await Promise.all([
                this.loadDisplayMode(),
                this.loadItems(),
            ]);
        },

        async loadItems(showLoader = true): Promise<void> {
            this.isLoading = showLoader;
            this.hasLoadError = false;

            try {
                this.items = await Shopware.Service('contentSystemLayoutOverviewService').getItems();
            } catch {
                this.items = [];
                this.hasLoadError = true;
            } finally {
                this.isLoading = false;
            }
        },

        async loadDisplayMode(): Promise<void> {
            const response = await Shopware.Service('userConfigService').search([DISPLAY_MODE_CONFIG_KEY]);
            const stored = (response?.data?.[DISPLAY_MODE_CONFIG_KEY] as string[] | undefined)?.[0];

            if (stored === 'grid' || stored === 'table') {
                this.displayMode = stored;
            }
        },

        async setDisplayMode(displayMode: DisplayMode): Promise<void> {
            if (this.displayMode === displayMode) {
                return;
            }

            this.displayMode = displayMode;

            try {
                await Shopware.Service('userConfigService').upsert({ [DISPLAY_MODE_CONFIG_KEY]: [displayMode] });
            } catch {
                // The choice still applies to this visit; it is only not stored for the next one.
            }
        },

        /**
         * A different view and a different sort order each add a step to the browser history; the search and the
         * selection replace the current step.
         */
        updateQuery(changes: LocationQueryRaw, addHistoryStep: boolean): Promise<unknown> {
            const query: LocationQueryRaw = { ...this.$route.query, ...changes };

            Object.keys(query).forEach((key) => {
                if (query[key] === undefined || query[key] === null || query[key] === '') {
                    delete query[key];
                }
            });

            const location = { name: 'sw.experience.studio.index', query };

            return addHistoryStep ? this.$router.push(location) : this.$router.replace(location);
        },

        selectView(view: LayoutOverviewView): Promise<unknown> {
            if (view === this.view) {
                return Promise.resolve();
            }

            return this.$router.push({
                name: 'sw.experience.studio.index',
                query: view === 'all' ? {} : { view },
            });
        },

        onSearch(search: string): Promise<unknown> {
            return this.updateQuery({ search: search.trim() === '' ? undefined : search }, false);
        },

        searchAllItems(): Promise<unknown> {
            return this.$router.push({ name: 'sw.experience.studio.index', query: { search: this.search } });
        },

        sortBy(field: LayoutOverviewSortField, direction?: LayoutOverviewSortDirection): Promise<unknown> {
            return this.updateQuery({ sort: field, direction: direction ?? this.getNextDirection(field) }, true);
        },

        reverseSort(): Promise<unknown> {
            return this.sortBy(this.sort.field, this.sort.direction === 'asc' ? 'desc' : 'asc');
        },

        getNextDirection(field: LayoutOverviewSortField): LayoutOverviewSortDirection {
            if (this.sort.field === field) {
                return this.sort.direction === 'asc' ? 'desc' : 'asc';
            }

            // Dates and numbers start with the newest or the highest value.
            return field === 'lastEdit' || field === 'usage' ? 'desc' : 'asc';
        },

        getAriaSort(field: LayoutOverviewSortField): 'ascending' | 'descending' | 'none' {
            if (this.sort.field !== field) {
                return 'none';
            }

            return this.sort.direction === 'asc' ? 'ascending' : 'descending';
        },

        selectItem(item: ContentSystemLayoutOverviewItem): Promise<unknown> {
            return this.updateQuery({ selected: item.id }, false);
        },

        closeDetails(): Promise<unknown> {
            return this.updateQuery({ selected: undefined }, false);
        },

        openInEditor(item: Pick<ContentSystemLayoutOverviewItem, 'id'>): Promise<unknown> {
            return this.$router.push({ name: 'sw.experience.studio.detail', params: { id: item.id } });
        },

        /** A new item opens in the editor at once. */
        onItemCreated(id: string): Promise<unknown> {
            this.isCreateModalOpen = false;

            return this.openInEditor({ id });
        },

        onItemKeydown(event: KeyboardEvent, item: ContentSystemLayoutOverviewItem): void {
            if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
                event.preventDefault();
                void this.openInEditor(item);

                return;
            }

            const step = { ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1 }[event.key];

            if (step === undefined) {
                return;
            }

            const next = this.listedItems[this.listedItems.findIndex((entry) => entry.id === item.id) + step];

            if (!next) {
                return;
            }

            event.preventDefault();
            void this.selectItem(next).then(() => this.focusItem(next));
        },

        focusItem(item: ContentSystemLayoutOverviewItem): void {
            const element = (this.$el as HTMLElement).querySelector<HTMLElement>(`[data-item-id="${item.id}"]`);

            element?.focus();
        },

        getViewLabel(view: LayoutOverviewView): string {
            return this.$t(`sw-experience-studio.overview.view.${view === 'landing_page' ? 'landingPage' : view}`);
        },

        getKindLabel(item: ContentSystemLayoutOverviewItem): string {
            return item.kind === null ? '' : this.$t(KIND_SNIPPETS[item.kind]);
        },

        getStatusLabel(item: ContentSystemLayoutOverviewItem): string {
            return this.$t(STATUS_SNIPPETS[item.status]);
        },

        getUsageLabel(item: ContentSystemLayoutOverviewItem): string {
            if (item.usage === null || item.kind === null || item.kind === 'landing_page') {
                return '';
            }

            if (item.usage === 0) {
                return this.$t('sw-experience-studio.overview.usage.notUsed');
            }

            return this.$t(`sw-experience-studio.overview.usage.${item.kind}`, { count: item.usage }, item.usage);
        },

        getAssignedLabel(item: ContentSystemLayoutOverviewItem): string {
            if (item.kind !== 'product' && item.kind !== 'category') {
                return '';
            }

            return this.$t(
                `sw-experience-studio.overview.assigned.${item.kind}`,
                { count: item.assignedCount },
                item.assignedCount,
            );
        },

        getStatusVariant(item: ContentSystemLayoutOverviewItem): 'positive' | 'attention' {
            return item.status === 'published' ? 'positive' : 'attention';
        },

        /**
         * The one fact a card shows next to the kind and the status: what uses a template, or the time of the last
         * edit for an item that shows no usage.
         */
        getFactLabel(item: ContentSystemLayoutOverviewItem): string {
            return (
                this.getUsageLabel(item) ||
                this.$t('sw-experience-studio.overview.edited', { date: this.formatDate(item.lastEditedAt) })
            );
        },

        getKindIcon(item: ContentSystemLayoutOverviewItem): string {
            return item.kind === null ? 'regular-layout' : VIEW_ICONS[item.kind];
        },

        getDefaultLabel(item: ContentSystemLayoutOverviewItem): string {
            if (item.default) {
                return this.$t('sw-experience-studio.overview.default.all');
            }

            if (item.defaultSalesChannels.length > 0) {
                return this.$t('sw-experience-studio.overview.default.salesChannels', {
                    salesChannels: item.defaultSalesChannels.map((salesChannel) => salesChannel.name).join(', '),
                });
            }

            return '';
        },

        /** The table shows the day and the month, and the year only when it is not the current one. */
        formatShortDate(value: string): string {
            const isCurrentYear = new Date(value).getFullYear() === new Date().getFullYear();

            return this.dateFilter(value, {
                day: 'numeric',
                month: 'short',
                year: isCurrentYear ? undefined : 'numeric',
            });
        },

        formatDate(value: string): string {
            return this.dateFilter(value, { hour: '2-digit', minute: '2-digit' });
        },
    },
});
