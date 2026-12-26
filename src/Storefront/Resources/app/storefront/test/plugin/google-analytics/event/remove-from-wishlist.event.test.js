import RemoveFromWishlistEvent from 'src/plugin/google-analytics/events/remove-from-wishlist.event';

describe('plugin/google-analytics/events/remove-from-wishlist.event', () => {
    let removeFromWishlistEvent;

    beforeEach(() => {
        window.gtag = jest.fn();

        // Mock PluginManager
        window.PluginManager = {
            getPlugin: jest.fn(() => null),
            initializePluginsInParentElement: jest.fn(),
        };

        removeFromWishlistEvent = new RemoveFromWishlistEvent();
        removeFromWishlistEvent.active = true;
    });

    afterEach(() => {
        document.body.innerHTML = '';
        jest.clearAllMocks();
    });

    test('supports returns true', async () => {
        expect(removeFromWishlistEvent.supports()).toBe(true);
    });

    test('fires remove_from_wishlist event with product page data', async () => {
        document.body.innerHTML = `
            <h1 class="product-detail-name">Test Product</h1>
            <div itemprop="brand"><meta itemprop="name" content="Test Brand"></div>
            <meta property="product:price:currency" content="EUR">
            <meta property="product:price:amount" content="99.99">
            <script type="application/ld+json">
                {"@type":"Product","sku":"product-123","name":"Test Product","brand":{"name":"Test Brand"},"offers":{"priceCurrency":"EUR","price":"99.99"}}
            </script>
        `;

        await removeFromWishlistEvent._sendEvent('product-123');

        expect(window.gtag).toHaveBeenCalledWith('event', 'remove_from_wishlist', {
            'currency': 'EUR',
            'value': 99.99,
            'items': [{
                'item_id': 'product-123',
                'item_name': 'Test Product',
                'item_brand': 'Test Brand',
                'price': 99.99,
            }],
        });
    });

    test('fires remove_from_wishlist event with line item data on checkout pages', async () => {
        document.body.innerHTML = `
            <div class="hidden-line-items-information" data-currency="EUR" data-value="199.98">
                <span class="hidden-line-item"
                    data-id="product-456"
                    data-name="Line Item Product"
                    data-quantity="1"
                    data-price="49.99"
                    data-discount="10"
                    data-brand="Line Item Brand"
                    data-category-1="Category 1"
                    data-category-2="Category 2">
                </span>
            </div>
        `;

        await removeFromWishlistEvent._sendEvent('product-456');

        expect(window.gtag).toHaveBeenCalledWith('event', 'remove_from_wishlist', {
            'currency': 'EUR',
            'value': 49.99,
            'items': [{
                'item_id': 'product-456',
                'item_name': 'Line Item Product',
                'item_brand': 'Line Item Brand',
                'price': 49.99,
                'discount': 10,
                'item_category': 'Category 1',
                'item_category2': 'Category 2',
            }],
        });
    });

    test('does not fire event on form submit when not active', async () => {
        removeFromWishlistEvent.active = false;

        const form = document.createElement('form');
        form.classList.add('product-wishlist-form');
        form.setAttribute('action', '/wishlist/product/delete/product-123');

        await removeFromWishlistEvent._onFormSubmit({ target: form });

        expect(window.gtag).not.toHaveBeenCalled();
    });

    test('does not fire event on product removed when not active', async () => {
        removeFromWishlistEvent.active = false;

        await removeFromWishlistEvent._onProductRemoved({
            detail: { productId: 'product-123' },
        });

        expect(window.gtag).not.toHaveBeenCalled();
    });

    test('does not fire event when productId is missing from event', async () => {
        await removeFromWishlistEvent._onProductRemoved({
            detail: {},
        });

        expect(window.gtag).not.toHaveBeenCalled();
    });

    test('extracts product ID from form action URL', async () => {
        const form = document.createElement('form');
        form.setAttribute('action', '/wishlist/product/delete/abc123-def456');

        const productId = removeFromWishlistEvent._extractProductIdFromForm(form);

        expect(productId).toBe('abc123-def456');
    });

    test('returns null when form action does not match pattern', async () => {
        const form = document.createElement('form');
        form.setAttribute('action', '/some/other/url');

        const productId = removeFromWishlistEvent._extractProductIdFromForm(form);

        expect(productId).toBeNull();
    });

    test('fires event with undefined values when no product data available', async () => {
        document.body.innerHTML = '';

        await removeFromWishlistEvent._sendEvent('product-unknown');

        expect(window.gtag).toHaveBeenCalledWith('event', 'remove_from_wishlist', {
            'currency': undefined,
            'value': undefined,
            'items': [{
                'item_id': 'product-unknown',
                'item_name': undefined,
                'item_brand': undefined,
            }],
        });
    });

    test('prefers product page data over line item data', async () => {
        document.body.innerHTML = `
            <h1 class="product-detail-name">Product Page Name</h1>
            <div itemprop="brand"><meta itemprop="name" content="Product Page Brand"></div>
            <meta property="product:price:currency" content="EUR">
            <meta property="product:price:amount" content="79.99">
            <script type="application/ld+json">
                {"@type":"Product","sku":"product-789","name":"Product Page Name","brand":{"name":"Product Page Brand"},"offers":{"priceCurrency":"EUR","price":"79.99"}}
            </script>
            <div class="hidden-line-items-information" data-currency="USD" data-value="100.00">
                <span class="hidden-line-item"
                    data-id="product-789"
                    data-name="Line Item Name"
                    data-price="50.00"
                    data-brand="Line Item Brand">
                </span>
            </div>
        `;

        await removeFromWishlistEvent._sendEvent('product-789');

        expect(window.gtag).toHaveBeenCalledWith('event', 'remove_from_wishlist', {
            'currency': 'EUR',
            'value': 79.99,
            'items': [{
                'item_id': 'product-789',
                'item_name': 'Product Page Name',
                'item_brand': 'Product Page Brand',
                'price': 79.99,
            }],
        });
    });

    test('falls back to line item data when product page data has no name', async () => {
        document.body.innerHTML = `
            <meta property="product:price:currency" content="EUR">
            <div class="hidden-line-items-information" data-currency="USD" data-value="100.00">
                <span class="hidden-line-item"
                    data-id="product-fallback"
                    data-name="Fallback Name"
                    data-price="25.00"
                    data-brand="Fallback Brand">
                </span>
            </div>
        `;

        await removeFromWishlistEvent._sendEvent('product-fallback');

        expect(window.gtag).toHaveBeenCalledWith('event', 'remove_from_wishlist', {
            'currency': 'USD',
            'value': 25.00,
            'items': [{
                'item_id': 'product-fallback',
                'item_name': 'Fallback Name',
                'item_brand': 'Fallback Brand',
                'price': 25.00,
            }],
        });
    });

    test('fires event on form submit for wishlist form', async () => {
        document.body.innerHTML = `
            <script type="application/ld+json">
                {"@type":"Product","sku":"abc123-def456-789","name":"Test Product","offers":{"priceCurrency":"EUR","price":"99.99"}}
            </script>
            <h1 class="product-detail-name">Test Product</h1>
            <meta property="product:price:currency" content="EUR">
            <meta property="product:price:amount" content="99.99">
        `;

        const form = document.createElement('form');
        form.classList.add('product-wishlist-form');
        form.setAttribute('action', '/wishlist/product/delete/abc123-def456-789');
        form.submit = jest.fn();
        const event = { target: form, defaultPrevented: false, preventDefault: jest.fn() };

        await removeFromWishlistEvent._onFormSubmit(event);

        // the submit is held back until the event is sent
        expect(event.preventDefault).toHaveBeenCalled();
        expect(form.submit).toHaveBeenCalled();

        expect(window.gtag).toHaveBeenCalledWith('event', 'remove_from_wishlist', expect.objectContaining({
            'items': [{
                'item_id': 'abc123-def456-789',
                'item_name': 'Test Product',
                'item_brand': undefined,
                'price': 99.99,
            }],
        }));
    });

    test('does not fire event on form submit for non-wishlist form', async () => {
        const form = document.createElement('form');
        form.classList.add('some-other-form');

        await removeFromWishlistEvent._onFormSubmit({ target: form });

        expect(window.gtag).not.toHaveBeenCalled();
    });

    test('leaves a submit another handler prevented to that handler', async () => {
        // the guest wishlist removes the product through the wishlist storage, reported by its own event
        const form = document.createElement('form');
        form.classList.add('product-wishlist-form');
        form.setAttribute('action', '/wishlist/product/delete/abc123');
        form.submit = jest.fn();

        await removeFromWishlistEvent._onFormSubmit({ target: form, defaultPrevented: true });

        expect(window.gtag).not.toHaveBeenCalled();
        expect(form.submit).not.toHaveBeenCalled();
    });

    test('reports the requested categories of a product on the wishlist page', async () => {
        window.router = { 'frontend.analytics.product-categories': '/widgets/analytics/product-categories' };
        global.fetch = jest.fn(() => Promise.resolve({ ok: true, json: () => Promise.resolve(['Clothing']) }));
        document.body.innerHTML = `
            <div class="card product-box" data-product-information='{"id":"abc123","name":"Shirt","sku":"SW1"}'>
                <form class="product-wishlist-form" action="/wishlist/product/delete/abc123"></form>
            </div>
        `;
        const form = document.querySelector('form');
        form.submit = jest.fn();

        await removeFromWishlistEvent._onFormSubmit({ target: form, defaultPrevented: false, preventDefault: jest.fn() });

        expect(window.gtag).toHaveBeenCalledWith('event', 'remove_from_wishlist', expect.objectContaining({
            'items': [expect.objectContaining({ 'item_id': 'SW1', 'item_category': 'Clothing' })],
        }));
        expect(form.submit).toHaveBeenCalled();

        delete window.router;
        delete global.fetch;
    });

    // the removal must not wait for a categories request that does not answer
    test('removes the product without categories when the categories request times out', async () => {
        jest.useFakeTimers();
        window.router = { 'frontend.analytics.product-categories': '/widgets/analytics/product-categories' };
        global.fetch = jest.fn((url, { signal }) => new Promise((resolve, reject) => {
            signal.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')));
        }));
        document.body.innerHTML = `
            <div class="card product-box" data-product-information='{"id":"abc123","name":"Shirt","sku":"SW1"}'>
                <form class="product-wishlist-form" action="/wishlist/product/delete/abc123"></form>
            </div>
        `;
        const form = document.querySelector('form');
        form.submit = jest.fn();

        const submitted = removeFromWishlistEvent._onFormSubmit({ target: form, defaultPrevented: false, preventDefault: jest.fn() });
        expect(form.submit).not.toHaveBeenCalled();

        jest.advanceTimersByTime(1000);
        await submitted;

        expect(window.gtag).toHaveBeenCalledWith('event', 'remove_from_wishlist', expect.objectContaining({
            'items': [expect.not.objectContaining({ 'item_category': expect.anything() })],
        }));
        expect(form.submit).toHaveBeenCalled();

        jest.useRealTimers();
        delete window.router;
        delete global.fetch;
    });

    // the categories request only answers after the shopper revoked the tracking consent
    function revokeConsentDuringCategoryRequest(event) {
        window.router = { 'frontend.analytics.product-categories': '/widgets/analytics/product-categories' };
        global.fetch = jest.fn(() => {
            event.disable();

            return Promise.resolve({ ok: true, json: () => Promise.resolve(['Clothing']) });
        });
    }

    function cleanUpCategoryRequest() {
        delete window.activeRoute;
        delete window.router;
        delete global.fetch;
    }

    test('fires remove_from_wishlist when the wishlist storage removes a product', async () => {
        document.body.innerHTML = `
            <h1 class="product-detail-name">Shirt</h1>
            <script type="application/ld+json">{"@type":"Product","name":"Shirt"}</script>
        `;

        await removeFromWishlistEvent._onProductRemoved({ detail: { productId: 'product-1' } });

        expect(window.gtag).toHaveBeenCalledWith('event', 'remove_from_wishlist', expect.objectContaining({
            'items': [expect.objectContaining({ 'item_id': 'product-1', 'item_name': 'Shirt' })],
        }));
    });

    test('does not fire when the consent is revoked while the categories are requested', async () => {
        document.body.innerHTML = '<h1 class="product-detail-name">Shirt</h1>';
        revokeConsentDuringCategoryRequest(removeFromWishlistEvent);

        await removeFromWishlistEvent._onProductRemoved({ detail: { productId: 'product-1' } });

        expect(global.fetch).toHaveBeenCalled();
        expect(window.gtag).not.toHaveBeenCalled();

        cleanUpCategoryRequest();
    });
});
