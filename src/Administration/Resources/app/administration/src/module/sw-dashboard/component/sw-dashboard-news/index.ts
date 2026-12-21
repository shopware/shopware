import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';
import template from './sw-dashboard-news.html.twig';
import './sw-dashboard-news.scss';

const USER_CONFIG_KEY = 'core.dashboardNews';
const MAX_HIGHLIGHTS = 3;
const MAX_ROWS = 5;
const MAX_DISMISSED = 200;

/**
 * @sw-package after-sales
 */
/**
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['dashboardNewsService', 'userConfigService'],

    data(): {
        isLoading: boolean;
        hasFailed: boolean;
        items: DashboardNewsItem[];
        dismissedIds: string[];
    } {
        return {
            isLoading: false,
            hasFailed: false,
            items: [],
            dismissedIds: [],
        };
    },

    computed: {
        isEnabled(): boolean {
            return Shopware.Feature.isActive('DASHBOARD_NEWS');
        },

        visibleItems(): DashboardNewsItem[] {
            return this.items.filter((item) => !this.dismissedIds.includes(item.id));
        },

        highlights(): DashboardNewsItem[] {
            return this.visibleItems.filter((item) => item.type === 'highlight').slice(0, MAX_HIGHLIGHTS);
        },

        rows(): DashboardNewsItem[] {
            return this.visibleItems.filter((item) => item.type === 'row').slice(0, MAX_ROWS);
        },

        isVisible(): boolean {
            return this.isEnabled && !this.hasFailed && (this.isLoading || this.visibleItems.length > 0);
        },
    },

    created() {
        void this.createdComponent();
    },

    methods: {
        async createdComponent() {
            if (!this.isEnabled) {
                return;
            }

            this.isLoading = true;

            try {
                const [response, dismissedIds] = await Promise.all([
                    this.dashboardNewsService.getNews(),
                    this.loadDismissedIds(),
                ]);

                this.dismissedIds = dismissedIds;
                this.items = response.items;
            } catch {
                this.hasFailed = true;
            } finally {
                this.isLoading = false;
            }
        },

        async loadDismissedIds(): Promise<string[]> {
            try {
                const response = await this.userConfigService.search([USER_CONFIG_KEY]);
                const stored = response?.data?.[USER_CONFIG_KEY];

                return Array.isArray(stored) ? (stored as string[]) : [];
            } catch {
                return [];
            }
        },

        async onDismiss(id: string) {
            const feedIds = this.items.map((item) => item.id);

            this.dismissedIds = [...this.dismissedIds, id]
                .filter((dismissedId, index, all) => all.indexOf(dismissedId) === index)
                .filter((dismissedId) => feedIds.includes(dismissedId))
                .slice(-MAX_DISMISSED);

            // The dismissed button is gone, so keyboard focus would fall back to the page
            void this.$nextTick(() => {
                (this.$refs.headline as HTMLElement | undefined)?.focus();
            });

            try {
                await this.userConfigService.upsert({ [USER_CONFIG_KEY]: this.dismissedIds });
            } catch {
                // The item stays hidden until the dashboard is opened again
            }
        },
    },
});
