import type { PropType } from 'vue';
import type { RouteLocationNamedRaw } from 'vue-router';
import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';
import resolveNewsRoute from '../../helper/news-route.helper';
import template from './sw-dashboard-news-highlight.html.twig';
import './sw-dashboard-news-highlight.scss';

/**
 * @sw-package after-sales
 */
/**
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        item: {
            type: Object as PropType<DashboardNewsItem>,
            required: true,
        },
    },

    inject: ['acl'],

    emits: ['dismiss'],

    computed: {
        externalUrl(): string | null {
            return 'url' in this.item.action ? this.item.action.url : null;
        },

        adminRoute(): RouteLocationNamedRaw | null {
            return resolveNewsRoute(this.item.action, this.$router, this.acl);
        },
    },

    methods: {
        openRoute() {
            if (this.adminRoute) {
                void this.$router.push(this.adminRoute);
            }
        },
    },
});
