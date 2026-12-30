import type { PropType } from 'vue';
import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';
import type { DashboardNewsLink } from '../../helper/news-route.helper';
import template from './sw-dashboard-news-row.html.twig';
import './sw-dashboard-news-row.scss';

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

        link: {
            type: Object as PropType<DashboardNewsLink>,
            required: true,
        },
    },

    emits: ['dismiss'],

    computed: {
        date(): string {
            return Shopware.Utils.format.date(this.item.startDate, {
                year: undefined,
                month: 'short',
                hour: undefined,
                minute: undefined,
            });
        },
    },
});
