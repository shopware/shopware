import { test, expect, formatPrice } from '@fixtures/AcceptanceTest';

test(
    'Product should be added to the cart if stock:1 and clearance-sale:true.',
    {
        tag: [
            '@Product',
            '@Storefront',
        ],
    },
    async ({ ShopCustomer, TestDataService, StorefrontProductDetail, AddProductToCart }) => {
        const product = await TestDataService.createBasicProduct({
            stock: 1,
            isCloseout: true,
        });

        await ShopCustomer.goesTo(StorefrontProductDetail.url(product));
        await ShopCustomer.attemptsTo(AddProductToCart(product));
    },
);

test(
    'Product should not be added to the cart if stock:0 and clearance-sale:true.',
    {
        tag: [
            '@Product',
            '@Storefront',
        ],
    },
    async ({ ShopCustomer, TestDataService, StorefrontProductDetail }) => {
        const product = await TestDataService.createBasicProduct({
            stock: 0,
            isCloseout: true,
        });

        await ShopCustomer.goesTo(StorefrontProductDetail.url(product));
        await ShopCustomer.expects(StorefrontProductDetail.addToCartButton).toBeHidden();
    },
);

test(
    'Product should be added to the cart if stock:0 and clearance-sale:false.',
    {
        tag: [
            '@Product',
            '@Storefront',
        ],
    },
    async ({ ShopCustomer, TestDataService, StorefrontProductDetail, AddProductToCart }) => {
        const product = await TestDataService.createBasicProduct({
            stock: 0,
            isCloseout: false,
        });

        await ShopCustomer.goesTo(StorefrontProductDetail.url(product));
        await ShopCustomer.attemptsTo(AddProductToCart(product));
    },
);

test(
    'Product should be removed from existing cart if stock:0 and cleareance-sale is changed to true.',
    {
        tag: [
            '@Product',
            '@Storefront',
        ],
    },
    async ({
        ShopCustomer,
        TestDataService,
        AdminApiContext,
        StorefrontProductDetail,
        AddProductToCart,
        StorefrontCheckoutCart,
    }) => {
        const product = await TestDataService.createBasicProduct({
            stock: 0,
            isCloseout: false,
        });

        await ShopCustomer.goesTo(StorefrontProductDetail.url(product));
        await ShopCustomer.attemptsTo(AddProductToCart(product));

        await test.step('Set the clearance sale to true.', async () => {
            const editProductResponse = await AdminApiContext.patch(`product/${product.id}`, {
                data: {
                    isCloseout: true,
                },
            });

            expect(editProductResponse.ok()).toBeTruthy();
        });

        await ShopCustomer.goesTo(StorefrontCheckoutCart.url());
        await ShopCustomer.expects(StorefrontCheckoutCart.emptyCartAlert).toBeVisible();
    },
);

test(
    'Stock reached message should be displayed if stock is changed to 1 and clearance-sale:active after adding 2 products to the cart.',
    {
        tag: [
            '@Product',
            '@Storefront',
        ],
    },
    async ({
        ShopCustomer,
        TestDataService,
        AdminApiContext,
        StorefrontProductDetail,
        StorefrontCheckoutCart,
        AddProductToCart,
    }) => {
        const product = await TestDataService.createBasicProduct({
            stock: 2,
            isCloseout: true,
        });

        await ShopCustomer.goesTo(StorefrontProductDetail.url(product));

        // After the off-canvas cart opens, the header cart widget recalculates the cart. If the stock
        // changes while that request is running, it consumes the one-time "stock reached" error.
        // Only the widget request sent after the off-canvas request counts: the one from the page
        // load can still be running and must not be mistaken for it.
        let offCanvasRequested = false;
        const cartWidgetRefreshed = StorefrontProductDetail.page
            .waitForRequest(
                (request) => {
                    if (request.url().includes('/checkout/offcanvas')) {
                        offCanvasRequested = true;
                    }

                    return offCanvasRequested && request.url().includes('/widgets/checkout/info');
                },
                { timeout: 15_000 },
            )
            .then((request) => request.response());
        await ShopCustomer.attemptsTo(AddProductToCart(product, '2'));

        const cartWidgetResponse = await cartWidgetRefreshed;
        expect(cartWidgetResponse?.ok(), 'Header cart widget refresh after opening the off-canvas cart').toBe(true);

        await test.step('Set the stock of the product to 1.', async () => {
            const changeStockResponse = await AdminApiContext.patch(`product/${product.id}`, {
                data: {
                    stock: 1,
                },
            });

            expect(changeStockResponse.ok()).toBeTruthy();
        });

        await ShopCustomer.goesTo(StorefrontCheckoutCart.url());

        await ShopCustomer.expects(StorefrontCheckoutCart.stockReachedAlert).toContainText(product.name);
        await ShopCustomer.expects(StorefrontCheckoutCart.grandTotalPrice).toContainText(formatPrice(10.0));
    },
);
