import ViewSearchResults from 'src/plugin/google-analytics/events/view-search-results';

describe('plugin/google-analytics/events/view-search-results.event', () => {
    beforeEach(() => {
        window.gtag = jest.fn();
    });

    afterEach(() => {
        document.body.innerHTML = '';
        jest.clearAllMocks();
    });

    test('supportsContext returns true on search page', () => {
        expect(new ViewSearchResults().supportsContext({ activeRoute: 'frontend.search.page' })).toBe(true);
    });

    test('supportsContext returns false on other pages', () => {
        expect(new ViewSearchResults().supportsContext({ activeRoute: 'frontend.home.page' })).toBe(false);
        expect(new ViewSearchResults().supportsContext({ activeRoute: 'frontend.detail.page' })).toBe(false);
    });

    test('fires view_search_results event with search term', () => {
        document.body.innerHTML = `
            <input class="header-search-input" value="test search term">
        `;

        new ViewSearchResults().execute();

        expect(window.gtag).toHaveBeenCalledWith('event', 'view_search_results', {
            'search_term': 'test search term',
        });
    });
});

