import type { AppModuleDefinition } from 'src/core/service/api/app-modules.service';
import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';
import { opensAppPage, resolveNewsLink, type DashboardNewsLink } from '../../helper/news-route.helper';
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

    inject: [
        'dashboardNewsService',
        'userConfigService',
        'acl',
        'appModulesService',
    ],

    data(): {
        isLoading: boolean;
        items: DashboardNewsItem[];
        dismissedIds: string[];
        apps: AppModuleDefinition[];
    } {
        return {
            isLoading: false,
            items: [],
            dismissedIds: [],
            apps: [],
        };
    },

    computed: {
        isEnabled(): boolean {
            return Shopware.Feature.isActive('DASHBOARD_NEWS');
        },

        // Resolved once with the apps known at load time, so apps loaded later cannot move the items
        links(): Map<string, DashboardNewsLink> {
            const links = new Map<string, DashboardNewsLink>();

            this.items.forEach((item) => {
                const link = resolveNewsLink(item.action, this.$router, this.acl, this.apps);

                if (link) {
                    links.set(item.id, link);
                }
            });

            return links;
        },

        visibleItems(): DashboardNewsItem[] {
            // An item whose Admin page is missing or not allowed makes room for the next one
            return this.items.filter((item) => !this.dismissedIds.includes(item.id) && this.links.has(item.id));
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

                this.apps = await this.loadApps(response.items);
                this.dismissedIds = dismissedIds;
                this.items = response.items;
            } catch {
                // Without items the section stays hidden
            } finally {
                this.isLoading = false;
            }
        },

        async loadApps(items: DashboardNewsItem[]): Promise<AppModuleDefinition[]> {
            const appsStore = Shopware.Store.get('shopwareApps');

            if (appsStore.appsLoaded || !items.some((item) => opensAppPage(item.action))) {
                return appsStore.apps;
            }

            // The admin menu has no apps yet, so ask for them
            try {
                const apps = await this.appModulesService.fetchAppModules();

                // The admin menu may have loaded them meanwhile, then its list stays
                if (!appsStore.appsLoaded) {
                    appsStore.apps = apps;
                    appsStore.appsLoaded = true;
                }
            } catch {
                // Without the apps, the items that open the page of an app stay hidden
            }

            return appsStore.appsLoaded ? appsStore.apps : [];
        },

        async loadDismissedIds(): Promise<string[]> {
            // search() logs a failed request and resolves undefined instead of rejecting
            const response = await this.userConfigService.search([USER_CONFIG_KEY]);
            const stored = response?.data?.[USER_CONFIG_KEY];

            return Array.isArray(stored) ? (stored as string[]) : [];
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
