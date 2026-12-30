import groupBy from 'lodash-es/groupBy';
import type { TabItem } from '@shopware-ag/meteor-component-library/dist/esm/MtTabs';
import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';
import useDashboardNews from '../../composables/use-dashboard-news';
import focusNewsItem from '../../helper/focus-news-item.helper';
import template from './sw-dashboard-news-page.html.twig';
import './sw-dashboard-news-page.scss';

const EMPTY_STATE_ICONS = {
    error: 'regular-exclamation-triangle',
    noNews: 'regular-megaphone',
    allDismissed: 'regular-check-circle',
    nothingDismissed: 'regular-megaphone',
};

/**
 * @sw-package after-sales
 */
/**
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    setup() {
        return useDashboardNews();
    },

    data() {
        return {
            activeTab: 'all',
        };
    },

    metaInfo() {
        return {
            title: this.$createTitle(this.$t('sw-dashboard.news.headline')),
        };
    },

    computed: {
        tabs(): TabItem[] {
            return [
                { name: 'all', label: this.getTabLabel('sw-dashboard.news.tabAll', this.visibleItems) },
                { name: 'dismissed', label: this.getTabLabel('sw-dashboard.news.tabDismissed', this.dismissedItems) },
            ];
        },

        // An extension can add its own tab, which brings its own content
        activeNewsTab(): TabItem | undefined {
            return this.tabs.find(({ name }) => name === this.activeTab);
        },

        isDismissedTab(): boolean {
            return this.activeTab === 'dismissed';
        },

        activeItems(): DashboardNewsItem[] {
            return this.isDismissedTab ? this.dismissedItems : this.visibleItems;
        },

        itemsByMonth(): Record<string, DashboardNewsItem[]> {
            return groupBy(this.activeItems, ({ startDate }) =>
                Shopware.Utils.format.date(startDate, {
                    month: 'long',
                    day: undefined,
                    hour: undefined,
                    minute: undefined,
                }),
            );
        },

        emptyState(): keyof typeof EMPTY_STATE_ICONS | null {
            if (this.hasError) {
                return 'error';
            }

            if (!this.hasNews) {
                return 'noNews';
            }

            if (this.activeItems.length > 0) {
                return null;
            }

            return this.isDismissedTab ? 'nothingDismissed' : 'allDismissed';
        },

        emptyStateIcon(): string | null {
            return this.emptyState && EMPTY_STATE_ICONS[this.emptyState];
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            void this.loadNews();
        },

        getTabLabel(snippet: string, items: DashboardNewsItem[]): string {
            const label = this.$t(snippet);

            // Without loaded news there is nothing to count. The en space is the gap of the design
            return this.isLoading || this.hasError ? label : `${label}\u2002${items.length}`;
        },

        onRetry() {
            this.focusPanel();
            void this.loadNews();
        },

        onDismiss(id: string) {
            this.dismissItem(id, () => this.onUndo(id));
            this.focusPanel();
        },

        onUndo(id: string) {
            this.activeTab = 'all';

            void this.$nextTick(() => {
                const panel = this.$refs.panel as HTMLElement;

                focusNewsItem(panel, id, panel);
            });
        },

        onRestore(id: string) {
            this.restoreItem(id);
            this.focusPanel();
        },

        // The clicked button leaves the page, so keyboard focus would fall back to the start of the page
        focusPanel() {
            (this.$refs.panel as HTMLElement).focus({ preventScroll: true });
        },
    },
});
