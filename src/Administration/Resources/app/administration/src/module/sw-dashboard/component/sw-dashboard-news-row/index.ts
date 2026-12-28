import type { PropType } from 'vue';
import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';
import type { DashboardNewsLink } from '../../helper/news-route.helper';
import template from './sw-dashboard-news-row.html.twig';
import './sw-dashboard-news-row.scss';

type Category = NonNullable<DashboardNewsItem['category']>;

const CATEGORY_ICONS: Record<Category, string> = {
    release: 'regular-megaphone',
    product: 'regular-tag',
    ai: 'regular-sparkles',
    event: 'solid-clock',
};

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
        categoryIcon(): string {
            // An item without a category keeps the news icon in neutral colours
            return this.item.category ? CATEGORY_ICONS[this.item.category] : 'regular-megaphone';
        },

        categoryClass(): string {
            return `sw-dashboard-news-row__category--${this.item.category ?? 'none'}`;
        },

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
