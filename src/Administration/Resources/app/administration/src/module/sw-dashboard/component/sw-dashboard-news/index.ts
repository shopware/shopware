import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';
import useDashboardNews from '../../composables/use-dashboard-news';
import focusNewsItem from '../../helper/focus-news-item.helper';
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
            return this.isEnabled && (this.isLoading || this.hasNews);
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
                (this.$refs.headline as HTMLElement).focus();
            });
        },

        focusItem(id: string) {
            void this.$nextTick(() => {
                // The restored item is not shown when the items before it fill all places
                focusNewsItem(this.$el as HTMLElement, id, this.$refs.headline as HTMLElement);
            });
        },
    },
});
