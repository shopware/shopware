import LineItemHelper from 'src/plugin/google-analytics/line-item.helper';
import ProductCategoryHelper from 'src/plugin/google-analytics/product-category.helper';

describe('plugin/google-analytics/line-item.helper', () => {
    afterEach(() => {
        document.body.innerHTML = '';
        window.localStorage.clear();
    });

    describe('getLineItems', () => {
        test('returns line items with all data attributes', () => {
            document.body.innerHTML = `
                <div class="hidden-line-items-information" data-currency="EUR" data-value="199.98">
                    <span class="hidden-line-item"
                        data-id="product-123"
                        data-sku="product-123"
                        data-name="Test Product"
                        data-quantity="2"
                        data-price="99.99"
                        data-brand="Test Brand">
                    </span>
                </div>
            `;

            const lineItems = LineItemHelper.getLineItems();

            expect(lineItems).toHaveLength(1);
            expect(lineItems[0]).toEqual({
                item_id: 'product-123',
                item_name: 'Test Product',
                quantity: '2',
                price: '99.99',
                item_brand: 'Test Brand',
            });
        });

        test('returns line items with categories', () => {
            document.body.innerHTML = `
                <div class="hidden-line-items-information" data-currency="EUR" data-value="99.99">
                    <span class="hidden-line-item"
                        data-id="product-456"
                        data-name="Categorized Product"
                        data-quantity="1"
                        data-price="49.99"
                        data-brand="Brand"
                        data-category-1="Category 1"
                        data-category-2="Category 2"
                        data-category-3="Category 3">
                    </span>
                </div>
            `;

            const lineItems = LineItemHelper.getLineItems();

            expect(lineItems[0]).toMatchObject({
                item_category: 'Category 1',
                item_category2: 'Category 2',
                item_category3: 'Category 3',
            });
        });

        // a product added on the homepage or the search has no categories in its line item payload
        test('fills missing categories with the ones requested when the product was added', () => {
            ProductCategoryHelper.remember('product-1', { item_category: 'Requested' });
            ProductCategoryHelper.remember('product-2', { item_category: 'Requested' });
            document.body.innerHTML = `
                <div class="hidden-line-items-information">
                    <span class="hidden-line-item" data-id="product-1"></span>
                    <span class="hidden-line-item" data-id="product-2" data-category-1="From payload"></span>
                </div>
            `;

            const lineItems = LineItemHelper.getLineItems();

            expect(lineItems[0].item_category).toBe('Requested');
            expect(lineItems[1].item_category).toBe('From payload');
            expect(LineItemHelper.getProductIds()).toEqual(['product-1', 'product-2']);
        });

        test('returns multiple line items', () => {
            document.body.innerHTML = `
                <div class="hidden-line-items-information" data-currency="EUR" data-value="150.00">
                    <span class="hidden-line-item"
                        data-id="product-1"
                        data-sku="product-1"
                        data-name="Product 1"
                        data-quantity="1"
                        data-price="50.00">
                    </span>
                    <span class="hidden-line-item"
                        data-id="product-2"
                        data-sku="product-2"
                        data-name="Product 2"
                        data-quantity="2"
                        data-price="50.00">
                    </span>
                </div>
            `;

            const lineItems = LineItemHelper.getLineItems();

            expect(lineItems).toHaveLength(2);
            expect(lineItems[0].item_id).toBe('product-1');
            expect(lineItems[1].item_id).toBe('product-2');
        });
    });

    describe('getAdditionalProperties', () => {
        test('returns currency, shipping, value and tax', () => {
            document.body.innerHTML = `
                <div class="hidden-line-items-information"
                    data-currency="EUR"
                    data-shipping="4.99"
                    data-value="104.98"
                    data-tax="16.76">
                </div>
            `;

            const props = LineItemHelper.getAdditionalProperties();

            expect(props).toEqual({
                currency: 'EUR',
                shipping: '4.99',
                value: '104.98',
                tax: '16.76',
                coupon: '',
            });
        });

        test('returns empty properties without the hidden line items', () => {
            expect(LineItemHelper.getAdditionalProperties()).toEqual({
                currency: undefined,
                shipping: undefined,
                value: undefined,
                tax: undefined,
                coupon: '',
            });
        });

        test('joins the distinct promotion codes into the coupon', () => {
            document.body.innerHTML = `
                <div class="hidden-line-items-information" data-currency="EUR" data-value="80">
                    <span class="hidden-line-item-coupon" data-code="SUMMER"></span>
                    <span class="hidden-line-item-coupon" data-code="SUMMER"></span>
                    <span class="hidden-line-item-coupon" data-code="VIP"></span>
                </div>
            `;

            expect(LineItemHelper.getAdditionalProperties().coupon).toBe('SUMMER, VIP');
        });
    });

    describe('getProductData', () => {
        test('returns null when no hidden-line-items-information exists', () => {
            document.body.innerHTML = '';

            const productData = LineItemHelper.getProductData('product-123');

            expect(productData).toBeNull();
        });

        test('returns null when product is not found in line items', () => {
            document.body.innerHTML = `
                <div class="hidden-line-items-information" data-currency="EUR" data-value="99.99">
                    <span class="hidden-line-item"
                        data-id="product-other"
                        data-name="Other Product">
                    </span>
                </div>
            `;

            const productData = LineItemHelper.getProductData('product-not-found');

            expect(productData).toBeNull();
        });

        test('returns product data for matching product ID', () => {
            document.body.innerHTML = `
                <div class="hidden-line-items-information" data-currency="EUR" data-value="199.98">
                    <span class="hidden-line-item"
                        data-id="product-123"
                        data-sku="product-123"
                        data-name="Test Product"
                        data-quantity="2"
                        data-price="99.99"
                        data-brand="Test Brand">
                    </span>
                </div>
            `;

            const productData = LineItemHelper.getProductData('product-123');

            expect(productData).toEqual({
                id: 'product-123',
                name: 'Test Product',
                brand: 'Test Brand',
                value: '99.99',
                currency: 'EUR',
                categories: {},
            });
        });

        test('returns product data with categories', () => {
            document.body.innerHTML = `
                <div class="hidden-line-items-information" data-currency="USD" data-value="75.00">
                    <span class="hidden-line-item"
                        data-id="product-456"
                        data-sku="product-456"
                        data-name="Categorized Product"
                        data-price="25.00"
                        data-brand="Brand"
                        data-category-1="Electronics"
                        data-category-2="Phones">
                    </span>
                </div>
            `;

            const productData = LineItemHelper.getProductData('product-456');

            expect(productData).toEqual({
                id: 'product-456',
                name: 'Categorized Product',
                brand: 'Brand',
                value: '25.00',
                currency: 'USD',
                categories: {
                    item_category: 'Electronics',
                    item_category2: 'Phones',
                },
            });
        });

        test('finds product among multiple line items', () => {
            document.body.innerHTML = `
                <div class="hidden-line-items-information" data-currency="EUR" data-value="150.00">
                    <span class="hidden-line-item"
                        data-id="product-1"
                        data-sku="product-1"
                        data-name="First Product"
                        data-price="50.00">
                    </span>
                    <span class="hidden-line-item"
                        data-id="product-2"
                        data-sku="product-2"
                        data-name="Second Product"
                        data-price="100.00"
                        data-brand="Second Brand">
                    </span>
                </div>
            `;

            const productData = LineItemHelper.getProductData('product-2');

            expect(productData).toEqual({
                id: 'product-2',
                name: 'Second Product',
                brand: 'Second Brand',
                value: '100.00',
                currency: 'EUR',
                categories: {},
            });
        });
    });

    describe('findLineItemElement', () => {
        test('finds the line item by its id', () => {
            document.body.innerHTML = `
                <span class="hidden-line-item" data-id="product-1" data-line-item-id="custom"></span>
                <span class="hidden-line-item" data-id="product-1" data-line-item-id="product-1"></span>
            `;

            expect(LineItemHelper.findLineItemElement('product-1')).toBe(document.querySelectorAll('.hidden-line-item')[1]);
        });

        test('finds the line item by the product id when a theme renders no line item id', () => {
            document.body.innerHTML = '<span class="hidden-line-item" data-id="product-1"></span>';

            expect(LineItemHelper.findLineItemElement('product-1')).toBe(document.querySelector('.hidden-line-item'));
        });

        test('ignores another line item of the same product', () => {
            document.body.innerHTML = '<span class="hidden-line-item" data-id="product-1" data-line-item-id="custom"></span>';

            expect(LineItemHelper.findLineItemElement('product-1')).toBeUndefined();
        });
    });
});
