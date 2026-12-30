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

        // The only highlight is one wide card with its text, on the news page every item is part of a list
        layout: {
            type: String as PropType<'card' | 'wide' | 'list'>,
            required: false,
            default: 'card',
        },

        isDismissed: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    emits: ['dismiss', 'restore'],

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

        dismissLabel(): string {
            return this.$t(this.isDismissed ? 'sw-dashboard.news.restoreLabel' : 'sw-dashboard.news.dismissLabel', {
                title: this.item.title,
            });
        },
    },

    methods: {
        onDismissOrRestore() {
            this.$emit(this.isDismissed ? 'restore' : 'dismiss', this.item.id);
        },
    },
});
