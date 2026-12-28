import type { PropType } from 'vue';
import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';
import type { DashboardNewsLink } from '../../helper/news-route.helper';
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

        link: {
            type: Object as PropType<DashboardNewsLink>,
            required: true,
        },

        // The only highlight is one wide card with its text
        wide: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    emits: ['dismiss'],

    computed: {
        sourceLine(): string {
            const date = Shopware.Utils.format.date(this.item.startDate, {
                month: 'short',
                hour: undefined,
                minute: undefined,
            });

            return [
                this.item.source,
                date,
            ]
                .filter(Boolean)
                .join(' · ');
        },
    },
});
