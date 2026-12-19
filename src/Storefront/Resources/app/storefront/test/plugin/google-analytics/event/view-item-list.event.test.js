import ViewItemListEvent from 'src/plugin/google-analytics/events/view-item-list.event';

describe('plugin/google-analytics/events/view-item-list.event', () => {
    beforeEach(() => {
        window.gtag = jest.fn();
        window.currencyIsoCode = 'EUR';
        window.PluginManager = {
            getPluginInstances: jest.fn(() => []),
            initializePluginsInParentElement: jest.fn(),
        };
    });

    afterEach(() => {
        document.body.innerHTML = '';
        jest.clearAllMocks();
    });

    test('event is supported when listing wrapper is in the HTML', () => {
        document.body.innerHTML = '<div class="cms-element-product-listing-wrapper"></div>';
        expect(new ViewItemListEvent().supportsContext()).toBe(true);
    });

    test('event is not supported when listing wrapper is missing', () => {
        document.body.innerHTML = '<div class="other-content"></div>';
        expect(new ViewItemListEvent().supportsContext()).toBe(false);
    });

    test('fires view_item_list with currency, value, and categories', () => {
        document.body.innerHTML = `
            <nav aria-label="breadcrumb">
                <span class="breadcrumb-title">Electronics</span>
                <span class="breadcrumb-title">Computers</span>
            </nav>
            <div class="cms-element-product-listing-wrapper">
                <div class="product-box" data-product-information='{ "id": "1", "name": "Laptop", "price": 999.99, "sku": "product-1" }'></div>
                <div class="product-box" data-product-information='{ "id": "2", "name": "Desktop", "price": 1499.99, "sku": "product-2" }'></div>
            </div>
        `;

        new ViewItemListEvent().execute();

        expect(window.gtag).toHaveBeenCalledWith('event', 'view_item_list', {
            'currency': 'EUR',
            'value': 2499.98,
            'items': [
                { item_id: 'product-1', item_name: 'Laptop', price: 999.99, index: 0, item_category: 'Electronics', item_category2: 'Computers' },
                { item_id: 'product-2', item_name: 'Desktop', price: 1499.99, index: 1, item_category: 'Electronics', item_category2: 'Computers' },
            ],
        });
    });

    test('reports only listing products with their breadcrumb categories and index', () => {
        document.body.innerHTML = `
            <nav aria-label="breadcrumb"><span class="breadcrumb-title">Electronics</span></nav>
            <div class="cms-element-product-slider">
                <div class="product-box" data-product-information='{ "id": "1", "name": "Mug", "price": 9.5, "sku": "slider-1" }'></div>
            </div>
            <div class="cms-element-product-listing-wrapper">
                <div class="product-box" data-product-information='{ "id": "2", "name": "Laptop", "price": 999.99, "sku": "listing-1" }'></div>
            </div>
        `;

        new ViewItemListEvent().execute();

        expect(window.gtag).toHaveBeenCalledWith('event', 'view_item_list', expect.objectContaining({
            'items': [
                { item_id: 'listing-1', item_name: 'Laptop', price: 999.99, item_category: 'Electronics', index: 0 },
            ],
        }));
    });

    test('reports product elements of extensions that do not use the product box class', () => {
        document.body.innerHTML = `
            <div class="cms-element-product-listing-wrapper">
                <article class="custom-teaser" data-product-information='{ "id": "1", "name": "Teaser", "price": 49.5, "sku": "custom-1" }'></article>
            </div>
        `;

        new ViewItemListEvent().execute();

        expect(window.gtag).toHaveBeenCalledWith('event', 'view_item_list', {
            'currency': 'EUR',
            'value': 49.5,
            'items': [
                { item_id: 'custom-1', item_name: 'Teaser', price: 49.5, index: 0 },
            ],
        });
    });

    test('reports the list the products were presented in', () => {
        document.body.innerHTML = `
            <div class="cms-element-product-listing-wrapper" data-list-id="category:1" data-list-name="Shirts">
                <div class="cms-element-product-listing">
                    <div class="js-listing-wrapper" data-list-start="24">
                        <div class="product-box" data-product-information='{ "id": "1", "name": "Shirt", "price": 20, "sku": "SW10000" }'></div>
                    </div>
                </div>
            </div>
        `;

        new ViewItemListEvent().execute();

        expect(window.gtag).toHaveBeenCalledWith('event', 'view_item_list', expect.objectContaining({
            'item_list_id': 'category:1',
            'item_list_name': 'Shirts',
            'items': [expect.objectContaining({ item_id: 'SW10000', index: 24 })],
        }));
    });

    // GA4 shows which products a query found
    test('reports the search term of the search result', () => {
        document.body.innerHTML = `
            <div class="cms-element-product-listing-wrapper" data-list-id="search" data-list-name="Search results" data-list-search-term="guitar">
                <div class="product-box" data-product-information='{ "id": "1", "name": "Guitar", "price": 200, "sku": "SW10000" }'></div>
            </div>
        `;

        new ViewItemListEvent().execute();

        expect(window.gtag).toHaveBeenCalledWith('event', 'view_item_list', expect.objectContaining({
            'item_list_id': 'search',
            'search_term': 'guitar',
        }));
    });

    test('reports no search term for a list without one', () => {
        document.body.innerHTML = `
            <div class="cms-element-product-listing-wrapper" data-list-id="category:1" data-list-name="Shirts">
                <div class="product-box" data-product-information='{ "id": "1", "name": "Shirt", "price": 20, "sku": "SW10000" }'></div>
            </div>
        `;

        new ViewItemListEvent().execute();

        expect(window.gtag.mock.calls[0][2]).not.toHaveProperty('search_term');
    });

    // a page can render a listing and a slider, whose products belong to their own list
    test('reports only the products of the listing', () => {
        document.body.innerHTML = `
            <div class="cms-element-product-listing-wrapper">
                <div class="product-box" data-product-information='{ "id": "1", "name": "Shirt", "price": 20, "sku": "SW10000" }'></div>
            </div>
            <div class="cms-element-product-slider">
                <div class="product-box" data-product-information='{ "id": "2", "name": "Mug", "price": 5, "sku": "SW10001" }'></div>
            </div>
        `;

        new ViewItemListEvent().execute();

        expect(window.gtag).toHaveBeenCalledWith('event', 'view_item_list', expect.objectContaining({
            'value': 20,
            'items': [expect.objectContaining({ item_id: 'SW10000' })],
        }));
    });

    test('finds no products on a page without a product listing', () => {
        document.body.innerHTML = '<div class="product-box" data-product-information=\'{"sku":"SW10000"}\'></div>';

        expect(new ViewItemListEvent().getListItems()).toEqual([]);
    });

    test('does not fire event when no product items are found', () => {
        document.body.innerHTML = `
            <div class="cms-element-product-listing-wrapper">
                <!-- No product items -->
            </div>
        `;

        new ViewItemListEvent().execute();

        expect(window.gtag).not.toHaveBeenCalled();
    });

    test('subscribes to Listing plugin for AJAX updates and fires event on listing change', () => {
        document.body.innerHTML = `
            <div class="cms-element-product-listing-wrapper">
                <div class="product-box" data-product-information='{ "id": "product-1", "name": "Laptop", "price": 999.99 }'></div>
            </div>
        `;

        const mockEmitter = {
            subscribe: jest.fn(),
        };

        const mockPluginInstance = {
            $emitter: mockEmitter,
        };

        window.PluginManager.getPluginInstances.mockReturnValue([mockPluginInstance]);

        const event = new ViewItemListEvent();
        event.execute();

        // Verify it fired on initial page load
        expect(window.gtag).toHaveBeenCalledTimes(1);

        // Verify it subscribed to the Listing plugin's afterRenderResponse event
        expect(mockEmitter.subscribe).toHaveBeenCalledWith(
            'Listing/afterRenderResponse',
            expect.any(Function),
        );

        // Simulate a listing change (pagination/filter)
        const subscribeCallback = mockEmitter.subscribe.mock.calls[0][1];
        subscribeCallback();

        // Verify it fired again after listing change
        expect(window.gtag).toHaveBeenCalledTimes(2);
    });

    test('returns correct plugin name and events for EventAwareAnalyticsEvent', () => {
        const event = new ViewItemListEvent();

        expect(event.getPluginName()).toBe('Listing');
        expect(event.getEvents()).toHaveProperty('Listing/afterRenderResponse');
    });

    test('skips product elements without readable product information', () => {
        document.body.innerHTML = `
            <div class="cms-element-product-listing-wrapper">
                <div class="product-box"></div>
                <div class="product-box" data-product-information=""></div>
                <div class="product-box" data-product-information='{"broken'></div>
                <div class="product-box" data-product-information='{ "id": "1", "name": "Shirt", "price": 20, "sku": "SW10000" }'></div>
            </div>
        `;

        const warn = jest.spyOn(console, 'warn').mockImplementation(() => {});

        new ViewItemListEvent().execute();

        expect(window.gtag).toHaveBeenCalledWith('event', 'view_item_list', expect.objectContaining({
            'value': 20,
            'items': [expect.objectContaining({ item_id: 'SW10000' })],
        }));
        expect(warn).toHaveBeenCalledTimes(1);
        expect(warn).toHaveBeenCalledWith('[Google Analytics Plugin] Product information of a product box is not valid JSON. Skipping product.');

        warn.mockRestore();
    });
});
