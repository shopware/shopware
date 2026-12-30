import type { PropType } from 'vue';
import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';
import template from './sw-dashboard-news-category.html.twig';
import './sw-dashboard-news-category.scss';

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
        category: {
            type: String as PropType<Category>,
            required: false,
            default: undefined,
        },

        // Fills the place of a missing image
        banner: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    computed: {
        icon(): string {
            // An item without a category keeps the news icon in neutral colours
            return this.category ? CATEGORY_ICONS[this.category] : 'regular-megaphone';
        },

        classes(): Record<string, boolean> {
            return {
                [`sw-dashboard-news-category--${this.category ?? 'none'}`]: true,
                'sw-dashboard-news-category--banner': this.banner,
            };
        },
    },
});
