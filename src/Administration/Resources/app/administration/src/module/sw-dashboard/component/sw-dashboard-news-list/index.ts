import type { PropType } from 'vue';
import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';
import type { DashboardNewsLink } from '../../helper/news-route.helper';
import template from './sw-dashboard-news-list.html.twig';
import './sw-dashboard-news-list.scss';

/**
 * @sw-package after-sales
 */
/**
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        items: {
            type: Array as PropType<DashboardNewsItem[]>,
            required: true,
        },

        links: {
            type: Map as PropType<Map<string, DashboardNewsLink>>,
            required: true,
        },

        // One line per item, without its image and text
        compact: {
            type: Boolean,
            required: false,
            default: false,
        },

        isDismissed: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    emits: ['dismiss', 'restore'],
});
