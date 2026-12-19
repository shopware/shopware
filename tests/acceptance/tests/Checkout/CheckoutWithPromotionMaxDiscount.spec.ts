import { test, expect, formatPrice } from '@fixtures/AcceptanceTest';

const productGrossPrice = 1500;
const discountPercentage = 10;
const maxDiscountValue = 100;

test(
    'Shop customer gets the maximum discount value an admin set for a percentage promotion.',
    {
        tag: [
            '@Checkout',
            '@Storefront',
        ],
    },
    async ({
        ShopAdmin,
        ShopCustomer,
        AdminApiContext,
        TestDataService,
        DefaultSalesChannel,
        SalesChannelBaseConfig,
        AdminPromotionDetail,
        StorefrontProductDetail,
        StorefrontCheckoutCart,
        StorefrontCheckoutConfirm,
        StorefrontCheckoutFinish,
        Login,
        AddProductToCart,
        AddPromotionCodeToCart,
        ProceedFromCartToCheckout,
        ConfirmTermsAndConditions,
        SubmitOrder,
    }) => {
        const productPrices = [
            {
                currencyId: DefaultSalesChannel.salesChannel.currencyId,
                gross: productGrossPrice,
                linked: true,
                net: 1260.5042016807,
            },
            {
                currencyId: SalesChannelBaseConfig.defaultCurrencyId,
                gross: productGrossPrice,
                linked: true,
                net: 1260.5042016807,
            },
        ];
        const product = await TestDataService.createBasicProduct({ price: productPrices });
        // The maximum discount value is set in the default currency and converted into the sales channel currency.
        const currencyResponse = await AdminApiContext.get(`currency/${DefaultSalesChannel.salesChannel.currencyId}`);
        const { data: currency } = await currencyResponse.json();
        const expectedDiscount = Math.round(maxDiscountValue * currency.factor * 100) / 100;
        const discountedPrice = Math.round((productGrossPrice - expectedDiscount) * 100) / 100;
        expect(expectedDiscount).toBeLessThan((productGrossPrice * discountPercentage) / 100);

        const promotion = await TestDataService.createPromotionWithCode({
            discounts: [{ scope: 'cart', type: 'percentage', value: discountPercentage, considerAdvancedRules: false }],
        });

        await test.step('Admin sets the maximum discount value of the percentage discount.', async () => {
            await ShopAdmin.goesTo(AdminPromotionDetail.url(promotion.id, 'discounts'));

            const maxValueInput = AdminPromotionDetail.discountCards.getByLabel('Maximum discount value');
            await ShopAdmin.expects(maxValueInput).toBeVisible();
            await maxValueInput.fill(String(maxDiscountValue));
            await maxValueInput.press('Tab');

            await AdminPromotionDetail.saveButton.click();

            await expect
                .poll(async () => {
                    const response = await AdminApiContext.get(`promotion/${promotion.id}/discounts`);
                    const { data } = await response.json();

                    return data[0]?.maxValue;
                })
                .toBe(maxDiscountValue);
        });

        await test.step('Customer gets the maximum discount value instead of the percentage.', async () => {
            await ShopCustomer.attemptsTo(Login());

            await ShopCustomer.goesTo(StorefrontProductDetail.url(product));
            await ShopCustomer.attemptsTo(AddProductToCart(product));

            await ShopCustomer.goesTo(StorefrontCheckoutCart.url());
            await ShopCustomer.expects(StorefrontCheckoutCart.grandTotalPrice).toContainText(formatPrice(productGrossPrice));

            await ShopCustomer.attemptsTo(AddPromotionCodeToCart(promotion.name, promotion.code));
            await ShopCustomer.attemptsTo(ProceedFromCartToCheckout());
            await ShopCustomer.attemptsTo(ConfirmTermsAndConditions());

            const promotionLineItem = StorefrontCheckoutConfirm.getLineItemByPromotionName(promotion.name);
            await ShopCustomer.expects(promotionLineItem.promotionTotalPrice).toContainText(formatPrice(expectedDiscount));
            await ShopCustomer.expects(StorefrontCheckoutConfirm.grandTotalPrice).toContainText(
                formatPrice(discountedPrice),
            );

            await ShopCustomer.attemptsTo(SubmitOrder());
            await ShopCustomer.expects(StorefrontCheckoutFinish.grandTotalPrice).toContainText(formatPrice(discountedPrice));
        });

        const orderId = StorefrontCheckoutFinish.getOrderId();
        TestDataService.addCreatedRecord('order', orderId);

        await test.step('Validate that the order contains the capped discount.', async () => {
            const orderResponse = await AdminApiContext.post('search/order', {
                data: {
                    ids: [orderId],
                    associations: { lineItems: {} },
                },
            });
            expect(orderResponse.ok()).toBeTruthy();

            const { data } = await orderResponse.json();
            const order = data[0];

            expect(order.price.totalPrice).toBeCloseTo(discountedPrice, 2);
            expect(order.lineItems).toEqual(
                expect.arrayContaining([
                    expect.objectContaining({
                        type: 'promotion',
                        totalPrice: -expectedDiscount,
                    }),
                ]),
            );
        });
    },
);
