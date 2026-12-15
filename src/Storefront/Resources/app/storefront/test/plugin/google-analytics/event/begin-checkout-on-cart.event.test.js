import BeginCheckoutOnCartEvent from 'src/plugin/google-analytics/events/begin-checkout-on-cart.event';
import CheckoutStepHelper from 'src/plugin/google-analytics/checkout-step.helper';

describe('plugin/google-analytics/events/begin-checkout-on-cart.event', () => {
    beforeEach(() => {
        window.gtag = jest.fn();
        window.sessionStorage.clear();
    });

    afterEach(() => {
        document.body.innerHTML = '';
        jest.clearAllMocks();
    });

    test('clears the reported checkout steps so the new checkout reports them again', () => {
        CheckoutStepHelper.markReported('add_shipping_info');
        CheckoutStepHelper.markReported('add_payment_info');

        document.body.innerHTML = `
            <div class="hidden-line-items-information" data-currency="EUR"></div>
            <button class="begin-checkout-btn"></button>
        `;

        new BeginCheckoutOnCartEvent().execute();
        document.querySelector('.begin-checkout-btn').click();

        expect(CheckoutStepHelper.hasReported('add_shipping_info')).toBe(false);
        expect(CheckoutStepHelper.hasReported('add_payment_info')).toBe(false);
    });

    test('supportsContext returns true on cart page', () => {
        expect(new BeginCheckoutOnCartEvent().supportsContext({ activeRoute: 'frontend.checkout.cart.page' })).toBe(true);
    });

    test('supportsContext returns false on other pages', () => {
        expect(new BeginCheckoutOnCartEvent().supportsContext({ activeRoute: 'frontend.detail.page' })).toBe(false);
        expect(new BeginCheckoutOnCartEvent().supportsContext({ activeRoute: 'frontend.checkout.confirm.page' })).toBe(false);
    });

    test('fires begin_checkout event with currency and value when checkout button is clicked', () => {
        document.body.innerHTML = `
            <button class="begin-checkout-btn">Checkout</button>
            <div class="hidden-line-items-information" data-currency="EUR" data-value="199.98">
                <span class="hidden-line-item"
                    data-id="product-123"
                    data-sku="product-123"
                    data-name="Test Product"
                    data-quantity="2"
                    data-price="99.99">
                </span>
            </div>
        `;

        const event = new BeginCheckoutOnCartEvent();
        event.execute();

        const button = document.querySelector('.begin-checkout-btn');
        button.click();

        expect(window.gtag).toHaveBeenCalledWith('event', 'begin_checkout', {
            'currency': 'EUR',
            'value': 199.98,
            'items': [
                {
                    item_id: 'product-123',
                    item_name: 'Test Product',
                    quantity: 2,
                    price: 99.99,
                },
            ],
        });
    });

    test('reports the applied promotion codes as coupon', () => {
        document.body.innerHTML = `
            <button class="begin-checkout-btn">Checkout</button>
            <div class="hidden-line-items-information" data-currency="EUR" data-value="90">
                <span class="hidden-line-item"
                    data-id="product-123"
                    data-sku="product-123"
                    data-name="Test Product"
                    data-quantity="1"
                    data-price="100">
                </span>
                <span class="hidden-line-item-coupon" data-code="SAVE10"></span>
            </div>
        `;

        new BeginCheckoutOnCartEvent().execute();
        document.querySelector('.begin-checkout-btn').click();

        // the value is the position price after the discount, the item keeps its unit price
        expect(window.gtag).toHaveBeenCalledWith('event', 'begin_checkout', {
            'currency': 'EUR',
            'value': 90,
            'coupon': 'SAVE10',
            'items': [
                {
                    item_id: 'product-123',
                    item_name: 'Test Product',
                    quantity: 1,
                    price: 100,
                },
            ],
        });
    });

    test('does not register listener when checkout button is missing', () => {
        document.body.innerHTML = `
            <div class="hidden-line-items-information" data-currency="EUR" data-value="199.98"></div>
        `;

        const event = new BeginCheckoutOnCartEvent();
        event.execute();

        expect(window.gtag).not.toHaveBeenCalled();
    });
});

