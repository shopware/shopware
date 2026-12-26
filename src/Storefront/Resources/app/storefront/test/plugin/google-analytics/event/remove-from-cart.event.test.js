import ProductCategoryHelper from 'src/plugin/google-analytics/product-category.helper';
import RemoveFromCart from 'src/plugin/google-analytics/events/remove-from-cart.event';

describe('plugin/google-analytics/events/remove-from-cart.event', () => {
    beforeEach(() => {
        window.gtag = jest.fn();
    });

    afterEach(() => {
        document.body.innerHTML = '';
        jest.clearAllMocks();
    });

    test('supports returns true on any page', () => {
        expect(new RemoveFromCart().supports('', '', 'frontend.checkout.cart.page')).toBe(true);
        expect(new RemoveFromCart().supports('', '', 'frontend.detail.page')).toBe(true);
    });

    test('fires remove_from_cart event with currency and value when remove button is clicked', () => {
        document.body.innerHTML = `
            <button class="line-item-remove-button" data-product-id="product-123"></button>
            <div class="hidden-line-items-information" data-currency="EUR" data-value="199.98">
                <span class="hidden-line-item"
                    data-id="product-123"
                    data-name="Test Product"
                    data-quantity="2"
                    data-price="99.99"
                    data-brand="Test Brand"
                    data-category-1="Category 1">
                </span>
            </div>
        `;

        const event = new RemoveFromCart();
        event.execute();

        const button = document.querySelector('.line-item-remove-button');
        button.click();

        expect(window.gtag).toHaveBeenCalledWith('event', 'remove_from_cart', {
            'currency': 'EUR',
            'value': 199.98,
            'items': [{
                'item_id': 'product-123',
                'item_name': 'Test Product',
                'quantity': 2,
                'price': 99.99,
                'item_brand': 'Test Brand',
                'item_category': 'Category 1',
            }],
        });
    });

    test('reports the categories from when the product was added if the line item has none', () => {
        jest.spyOn(ProductCategoryHelper, 'get').mockReturnValue({ item_category: 'Shoes' });
        document.body.innerHTML = `
            <button class="line-item-remove-button" data-product-id="product-123"></button>
            <div class="hidden-line-items-information" data-currency="EUR">
                <span class="hidden-line-item" data-id="product-123" data-quantity="1" data-price="10"></span>
            </div>
        `;

        new RemoveFromCart().execute();
        document.querySelector('.line-item-remove-button').click();

        expect(window.gtag.mock.calls[0][2].items[0].item_category).toBe('Shoes');
        jest.restoreAllMocks();
    });

    test('does not report a line item that is not a product', () => {
        document.body.innerHTML = `
            <button class="line-item-remove-button" data-product-id="promotion-line-item"></button>
            <div class="hidden-line-items-information" data-currency="EUR"></div>
        `;

        const event = new RemoveFromCart();
        event.execute();

        const button = document.querySelector('.line-item-remove-button');
        button.click();

        expect(window.gtag).not.toHaveBeenCalled();
    });

    test('finds the product by its line item id when it differs from the product id', () => {
        document.body.innerHTML = `
            <button class="line-item-remove-button" data-product-id="api-line-item"></button>
            <div class="hidden-line-items-information" data-currency="EUR">
                <span class="hidden-line-item"
                    data-id="product-123"
                    data-line-item-id="api-line-item"
                    data-sku="SW10001"
                    data-name="Test Product"
                    data-quantity="2"
                    data-price="10.5">
                </span>
            </div>
        `;

        const event = new RemoveFromCart();
        event.execute();

        document.querySelector('.line-item-remove-button').click();

        expect(window.gtag).toHaveBeenCalledWith('event', 'remove_from_cart', {
            'currency': 'EUR',
            'value': 21,
            'items': [{
                'item_id': 'SW10001',
                'item_name': 'Test Product',
                'quantity': 2,
                'price': 10.5,
            }],
        });
    });

    test('reports the quantity of the off-canvas cart instead of the older cart page behind it', () => {
        const hiddenLineItem = quantity => `
            <div class="hidden-line-items-information" data-currency="EUR">
                <span class="hidden-line-item" data-id="product-123" data-line-item-id="product-123" data-quantity="${quantity}" data-price="10"></span>
            </div>
        `;
        document.body.innerHTML = `
            ${hiddenLineItem(1)}
            <div class="offcanvas cart-offcanvas">
                <div class="offcanvas-body">
                    <div class="offcanvas-cart">
                        <button class="line-item-remove-button" data-product-id="product-123"></button>
                    </div>
                    ${hiddenLineItem(5)}
                </div>
            </div>
        `;

        new RemoveFromCart().execute();
        document.querySelector('.line-item-remove-button').click();

        expect(window.gtag).toHaveBeenCalledWith('event', 'remove_from_cart', expect.objectContaining({
            'value': 50,
            'items': [expect.objectContaining({ quantity: 5 })],
        }));
    });

    test('does not fire event when clicking non-remove button', () => {
        document.body.innerHTML = `
            <button class="other-button" data-product-id="product-123"></button>
        `;

        const event = new RemoveFromCart();
        event.execute();

        const button = document.querySelector('.other-button');
        button.click();

        expect(window.gtag).not.toHaveBeenCalled();
    });

    test('does not fire for a remove button without a line item id', () => {
        document.body.innerHTML = `
            <button class="line-item-remove-button"></button>
            <div class="hidden-line-items-information" data-currency="EUR" data-value="20">
                <span class="hidden-line-item" data-id="product-123" data-name="Test Product" data-quantity="1" data-price="20"></span>
            </div>
        `;

        const event = new RemoveFromCart();
        event.execute();

        document.querySelector('.line-item-remove-button').click();

        expect(window.gtag).not.toHaveBeenCalled();
    });
});
