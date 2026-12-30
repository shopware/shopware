import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';
import useDashboardNews from '../../composables/use-dashboard-news';
import template from './sw-dashboard-news.html.twig';
import './sw-dashboard-news.scss';

const MAX_HIGHLIGHTS = 3;
const MAX_ROWS = 5;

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

    computed: {
        isEnabled(): boolean {
            return Shopware.Feature.isActive('DASHBOARD_NEWS');
        },

        highlights(): DashboardNewsItem[] {
            return this.visibleItems.filter((item) => item.type === 'highlight').slice(0, MAX_HIGHLIGHTS);
        },

        rows(): DashboardNewsItem[] {
            return this.visibleItems.filter((item) => item.type === 'row').slice(0, MAX_ROWS);
        },

        isVisible(): boolean {
            return this.isEnabled && (this.isLoading || this.visibleItems.length > 0);
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            if (this.isEnabled) {
                void this.loadNews();
            }
        },

        onDismiss(id: string) {
            this.dismissItem(id, () => this.focusItem(id));

            // The dismissed button is gone, so keyboard focus would fall back to the page
            void this.$nextTick(() => {
                (this.$refs.headline as HTMLElement | undefined)?.focus();
            });
        },

        focusItem(id: string) {
            void this.$nextTick(() => {
                const newsItems = (this.$refs.newsItems ?? []) as { item: DashboardNewsItem; $el: HTMLElement }[];
                const link = newsItems.find(({ item }) => item.id === id)?.$el.querySelector('a');

                // The restored item is not shown when the items before it fill all places
                (link ?? (this.$refs.headline as HTMLElement | undefined))?.focus();
            });
        },
    },
});
