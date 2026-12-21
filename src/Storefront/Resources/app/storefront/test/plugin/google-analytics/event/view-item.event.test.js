import Feature from 'src/helper/feature.helper';
import ViewItemEvent from 'src/plugin/google-analytics/events/view-item.event';
import ListAttributionHelper from 'src/plugin/google-analytics/list-attribution.helper';

describe('plugin/google-analytics/events/view-item.event', () => {
    beforeEach(() => {
        window.gtag = jest.fn();
        window.localStorage.clear();
        Feature.init({ JSON_LD_DATA: false });
    });

    afterEach(() => {
        document.body.innerHTML = '';
        jest.clearAllMocks();
    });

    test('supportsContext returns true on detail page', () => {
        expect(new ViewItemEvent().supportsContext({ activeRoute: 'frontend.detail.page' })).toBe(true);
    });

    test('the deprecated supports of a subclass still reaches supportsContext', () => {
        class LegacyViewItemEvent extends ViewItemEvent {
            supports(controllerName, actionName, activeRoute) {
                return super.supports(controllerName, actionName, activeRoute);
            }
        }

        expect(new LegacyViewItemEvent().supports('product', 'index', 'frontend.detail.page')).toBe(true);
        expect(new LegacyViewItemEvent().supports('product', 'index', 'frontend.home.page')).toBe(false);
    });

    test('supportsContext returns false on other pages', () => {
        expect(new ViewItemEvent().supportsContext({ activeRoute: 'frontend.checkout.cart.page' })).toBe(false);
        expect(new ViewItemEvent().supportsContext({ activeRoute: 'frontend.home.page' })).toBe(false);
    });

    test('fires view_item event with product data', () => {
        document.body.innerHTML = `
            <div itemtype="https://schema.org/Product">
                <span itemprop="sku">
                    product-123
                </span>
                <span itemprop="name">Test Product</span>
                <div itemprop="brand">
                    <meta itemprop="name" content="Test Brand">
                </div>
            </div>
            <meta property="product:price:currency" content="EUR">
            <meta property="product:price:amount" content="99.99">
            <nav aria-label="breadcrumb">
                <span class="breadcrumb-title">Category 1</span>
                <span class="breadcrumb-title">Category 2</span>
            </nav>
        `;

        new ViewItemEvent().execute();

        expect(window.gtag).toHaveBeenCalledWith('event', 'view_item', {
            'items': [{
                'item_id': 'product-123',
                'item_name': 'Test Product',
                'item_brand': 'Test Brand',
                'price': 99.99,
                'item_category': 'Category 1',
                'item_category2': 'Category 2',
            }],
            'currency': 'EUR',
            'value': 99.99,
        });
    });

    test('fires view_item event with JSON-LD product data', () => {
        Feature.init({ JSON_LD_DATA: true });

        const productData = {
            '@context': 'https://schema.org',
            '@type': 'Product',
            name: 'JSON-LD Product',
            sku: 'product-456',
            brand: {
                '@type': 'Brand',
                name: 'JSON-LD Brand',
            },
            offers: {
                '@type': 'Offer',
                priceCurrency: 'USD',
                price: '49.99',
            },
        };

        document.body.innerHTML = `
            <script type="application/ld+json">${JSON.stringify(productData)}</script>
            <nav aria-label="breadcrumb">
                <span class="breadcrumb-title">Category 1</span>
            </nav>
        `;

        new ViewItemEvent().execute();

        expect(window.gtag).toHaveBeenCalledWith('event', 'view_item', {
            'items': [{
                'item_id': 'product-456',
                'item_name': 'JSON-LD Product',
                'item_brand': 'JSON-LD Brand',
                'price': 49.99,
                'item_category': 'Category 1',
            }],
            'currency': 'USD',
            'value': 49.99,
        });
    });

    test('does not fire event when product itemtype is missing', () => {
        document.body.innerHTML = '<div>No product here</div>';

        const consoleSpy = jest.spyOn(console, 'warn').mockImplementation();
        new ViewItemEvent().execute();

        expect(window.gtag).not.toHaveBeenCalled();
        expect(consoleSpy).toHaveBeenCalled();
        consoleSpy.mockRestore();
    });

    test('does not fire event when product ID is missing', () => {
        document.body.innerHTML = `
            <div itemtype="https://schema.org/Product">
                <span itemprop="name">Test Product</span>
            </div>
        `;

        const consoleSpy = jest.spyOn(console, 'warn').mockImplementation();
        new ViewItemEvent().execute();

        expect(window.gtag).not.toHaveBeenCalled();
        expect(consoleSpy).toHaveBeenCalled();
        consoleSpy.mockRestore();
    });

    test('reports the list the product was selected from on the item, where view_item defines it', () => {
        // the listing displayed the parent, the detail page resolved to one of its variants
        ListAttributionHelper.remember('SW10000', { item_list_id: 'category:1', item_list_name: 'Shirts' }, 'parent-id');

        document.body.innerHTML = `
            <div itemtype="https://schema.org/Product">
                <span itemprop="sku">SW10000.1</span>
                <span itemprop="name">Test Product</span>
            </div>
            <div class="product-detail-buy" data-product-id="variant-id" data-product-parent-id="parent-id"></div>
        `;

        new ViewItemEvent().execute();

        const [, , parameters] = window.gtag.mock.calls[0];

        expect(parameters).not.toHaveProperty('item_list_id');
        expect(parameters.items[0]).toEqual(expect.objectContaining({
            'item_id': 'SW10000.1',
            'item_list_id': 'category:1',
            'item_list_name': 'Shirts',
        }));

        // a later direct visit of the product is not attributed to the list again
        window.gtag.mockClear();
        new ViewItemEvent().execute();

        expect(window.gtag.mock.calls[0][2].items[0]).not.toHaveProperty('item_list_id');
    });

    test('reports the search term of a product selected from the search result on the event', () => {
        ListAttributionHelper.remember('SW10000', { item_list_id: 'search', item_list_name: 'Search results', search_term: 'shirt' });

        document.body.innerHTML = `
            <div itemtype="https://schema.org/Product">
                <span itemprop="sku">SW10000</span>
                <span itemprop="name">Test Product</span>
            </div>
        `;

        new ViewItemEvent().execute();

        const [, , parameters] = window.gtag.mock.calls[0];

        expect(parameters.search_term).toBe('shirt');
        expect(parameters.items[0]).toEqual(expect.objectContaining({ 'item_list_id': 'search' }));
        expect(parameters.items[0]).not.toHaveProperty('search_term');
    });
});
