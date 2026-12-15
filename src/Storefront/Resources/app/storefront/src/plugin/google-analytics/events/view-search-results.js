import AnalyticsEvent from 'src/plugin/google-analytics/analytics-event';

export default class ViewSearchResults extends AnalyticsEvent
{
    /**
     * @param {Object} context
     * @param {string} context.activeRoute
     * @returns {boolean}
     */
    supportsContext({ activeRoute }) {
        return activeRoute === 'frontend.search.page';
    }

    execute() {
        if (!this.active) {
            return;
        }

        const searchInput = document.querySelector('.header-search-input');

        this.pushEvent('view_search_results', {
            'search_term': searchInput.value,
        }, { ecommerce: false });
    }
}
