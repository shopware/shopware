import AddPaymentInfoEvent from 'src/plugin/google-analytics/events/add-payment-info.event';

describe('plugin/google-analytics/events/add-payment-info.event', () => {
    beforeEach(() => {
        window.gtag = jest.fn();
        window.activeRoute = 'frontend.checkout.confirm.page';
        window.sessionStorage.clear();
    });

    afterEach(() => {
        document.body.innerHTML = '';
        jest.clearAllMocks();
    });

    test('fires only once per checkout when the auto-submit form reloads the page', () => {
        document.body.innerHTML = `
            <div class="hidden-line-items-information" data-currency="EUR">
                <span class="hidden-line-item"
                    data-id="product-123"
                    data-sku="product-123"
                    data-name="Test Product"
                    data-quantity="1"
                    data-price="49.99">
                </span>
            </div>
        `;

        // selecting a payment method auto-submits and reloads the confirm page,
        // which runs the event again for the same checkout
        new AddPaymentInfoEvent().execute();
        new AddPaymentInfoEvent().execute();
        new AddPaymentInfoEvent().execute();

        expect(window.gtag).toHaveBeenCalledTimes(1);
    });

    test('fires again when the customer selects a different payment method', () => {
        const markup = (type) => `
            <div class="hidden-line-items-information" data-currency="EUR">
                <span class="hidden-line-item"
                    data-id="product-123"
                    data-sku="product-123"
                    data-name="Test Product"
                    data-quantity="1"
                    data-price="49.99">
                </span>
            </div>
            <div class="payment-method-radio">
                <input type="radio" class="payment-method-input" checked>
                <div class="payment-method-description">
                    <strong>${type}</strong>
                </div>
            </div>
        `;

        document.body.innerHTML = markup('Invoice');
        new AddPaymentInfoEvent().execute();

        // the auto-submit reload renders the confirm page with the newly selected method
        document.body.innerHTML = markup('Credit Card');
        new AddPaymentInfoEvent().execute();

        // reloading again without changing anything stays silent
        new AddPaymentInfoEvent().execute();

        expect(window.gtag).toHaveBeenCalledTimes(2);
        expect(window.gtag).toHaveBeenNthCalledWith(1, 'event', 'add_payment_info', expect.objectContaining({
            'payment_type': 'Invoice',
        }));
        expect(window.gtag).toHaveBeenNthCalledWith(2, 'event', 'add_payment_info', expect.objectContaining({
            'payment_type': 'Credit Card',
        }));
    });

    test('supportsContext returns true on checkout confirm page', () => {
        expect(new AddPaymentInfoEvent().supportsContext({ activeRoute: 'frontend.checkout.confirm.page' })).toBe(true);
    });

    test('supportsContext returns false on other pages', () => {
        expect(new AddPaymentInfoEvent().supportsContext({ activeRoute: 'frontend.checkout.cart.page' })).toBe(false);
        expect(new AddPaymentInfoEvent().supportsContext({ activeRoute: 'frontend.detail.page' })).toBe(false);
    });

    test('fires add_payment_info event with payment type and line items', () => {
        document.body.innerHTML = `
            <div class="hidden-line-items-information" data-currency="EUR" data-value="199.98">
                <span class="hidden-line-item"
                    data-id="product-123"
                    data-sku="product-123"
                    data-name="Test Product"
                    data-quantity="2"
                    data-price="99.99"
                    data-brand="Test Brand"
                    data-category-1="Category 1">
                </span>
            </div>
            <div class="payment-method-radio">
                <input type="radio" class="payment-method-input" checked>
                <div class="payment-method-description">
                    <strong>Credit Card</strong>
                </div>
            </div>
        `;

        new AddPaymentInfoEvent().execute();

        expect(window.gtag).toHaveBeenCalledWith('event', 'add_payment_info', {
            'currency': 'EUR',
            'value': 199.98,
            'payment_type': 'Credit Card',
            'items': [
                {
                    item_id: 'product-123',
                    item_name: 'Test Product',
                    quantity: 2,
                    price: 99.99,
                    item_brand: 'Test Brand',
                    item_category: 'Category 1',
                },
            ],
        });
    });

    test('reports the applied promotion codes as coupon', () => {
        document.body.innerHTML = `
            <div class="hidden-line-items-information" data-currency="EUR">
                <span class="hidden-line-item-coupon" data-code="SAVE20"></span>
                <span class="hidden-line-item"
                    data-id="product-123"
                    data-sku="product-123"
                    data-name="Test Product"
                    data-quantity="1"
                    data-price="99.99">
                </span>
            </div>
            <div class="payment-method-radio">
                <input type="radio" class="payment-method-input" checked>
                <div class="payment-method-description">
                    <strong>Credit Card</strong>
                </div>
            </div>
        `;

        new AddPaymentInfoEvent().execute();

        expect(window.gtag).toHaveBeenCalledWith('event', 'add_payment_info', expect.objectContaining({
            'coupon': 'SAVE20',
        }));
    });

    test('does not fire event when no line items exist', () => {
        document.body.innerHTML = `
            <div class="hidden-line-items-information" data-currency="EUR" data-value="0"></div>
            <div class="payment-method-radio">
                <input type="radio" class="payment-method-input" checked>
                <div class="payment-method-description">
                    <strong>Invoice</strong>
                </div>
            </div>
        `;

        new AddPaymentInfoEvent().execute();

        expect(window.gtag).not.toHaveBeenCalled();
    });

    test('fires event with empty payment type when no payment method is selected', () => {
        document.body.innerHTML = `
            <div class="hidden-line-items-information" data-currency="EUR" data-value="49.99">
                <span class="hidden-line-item"
                    data-id="product-123"
                    data-sku="product-123"
                    data-name="Test Product"
                    data-quantity="1"
                    data-price="49.99">
                </span>
            </div>
        `;

        new AddPaymentInfoEvent().execute();

        expect(window.gtag).toHaveBeenCalledWith('event', 'add_payment_info', {
            'currency': 'EUR',
            'value': 49.99,
            'items': [
                {
                    item_id: 'product-123',
                    item_name: 'Test Product',
                    quantity: 1,
                    price: 49.99,
                },
            ],
        });
    });

    test('fires for a second payment method that has the same name as the first', () => {
        const markup = (id) => `
            <div class="hidden-line-items-information" data-currency="EUR">
                <span class="hidden-line-item" data-id="product-123" data-sku="product-123" data-name="Test Product"
                    data-quantity="1" data-price="49.99"></span>
            </div>
            <div class="payment-method-radio">
                <input type="radio" class="payment-method-input" value="${id}" checked>
                <div class="payment-method-description">
                    <strong>Standard</strong>
                </div>
            </div>
        `;

        document.body.innerHTML = markup('method-1');
        new AddPaymentInfoEvent().execute();
        document.body.innerHTML = markup('method-2');
        new AddPaymentInfoEvent().execute();
        new AddPaymentInfoEvent().execute();

        expect(window.gtag).toHaveBeenCalledTimes(2);
        expect(window.gtag).toHaveBeenNthCalledWith(2, 'event', 'add_payment_info', expect.objectContaining({
            'payment_type': 'Standard',
        }));
    });
});
