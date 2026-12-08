import { test, expect } from '@fixtures/AcceptanceTest';
import {
    getStorefrontContext,
    placeStoreApiOrder,
    readUpdateEntities,
    readUpdateSnapshot,
    UpdateIds,
} from '@helpers/update-helpers';

type OrderSnapshot = Record<string, unknown> & { id: string; orderNumber: string };

// the order's own identity differs between two orders of the same cart
const withoutIdentity = (order: OrderSnapshot) => ({ ...order, id: undefined, orderNumber: undefined });

// Runs after Update.spec.ts on the updated shop. In the major run the workflow has enabled the
// upcoming major flag and run its migrations before, so the shop has to work with the flag active.
// The data and smoke checks belong to https://github.com/shopware/shopware/issues/22863.
test(
    `Check the Shopware instance updated from ${process.env.SHOPWARE_UPDATE_FROM}.`,
    { tag: '@PostUpdate' },
    async ({ page, AdminApiContext, InstanceMeta }) => {
        const expectMajor = process.env.SHOPWARE_UPDATE_MAJOR === '1';

        expect(InstanceMeta.features['V6_8_0_0'] ?? false, 'state of the V6_8_0_0 flag').toBe(expectMajor);

        const storefrontResponse = await page.request.get(process.env.APP_URL);
        expect(storefrontResponse.status(), 'Storefront home page status').toBe(200);

        const firstRunWizardResponse = await AdminApiContext.post('./_action/store/frw/finish');
        expect(firstRunWizardResponse.ok(), '/_action/store/frw/finish request failed').toBeTruthy();

        await page.goto(process.env.ADMIN_URL);
        await expect(page.locator('css=.sw-admin-menu__header-logo').first()).toBeVisible({
            timeout: 60000,
        });

        await page.locator('css=.sw-admin-menu__user-actions-toggle').click();
        await expect(page.locator('css=.sw-version__info').first()).toContainText(InstanceMeta.version, {
            timeout: 60000,
        });
    },
);

test(
    `Check that the data created on ${process.env.SHOPWARE_UPDATE_FROM} is unchanged after the update.`,
    { tag: '@PostUpdate' },
    async ({ AdminApiContext }) => {
        const snapshot = readUpdateSnapshot();
        const after = await readUpdateEntities(AdminApiContext, snapshot.orderId);

        for (const [name, before] of Object.entries(snapshot.entities)) {
            expect.soft(after[name], `${name} after the update from ${snapshot.sourceVersion}`).toEqual(before);
        }

        await test.step('The customer created before the update orders the variant through the Store API', async () => {
            const context = await getStorefrontContext(AdminApiContext, snapshot.salesChannelId);
            const orderId = await placeStoreApiOrder(context);
            const order = (await readUpdateEntities(AdminApiContext, orderId)).order as OrderSnapshot;

            // amountNet is left out: with PROPORTIONAL_CART_TAXES (part of the 6.8 major flag) the percentage
            // promotion scales the product taxes instead of recalculating them, which can move the net by a cent
            expect({ ...withoutIdentity(order), amountNet: undefined }).toEqual({
                ...withoutIdentity(snapshot.entities.order as OrderSnapshot),
                amountNet: undefined,
            });
        });

        // the order lowers the stock of the variant: restore it, so the comparison above can run again
        const blueVariant = (snapshot.entities.products as { id: string; stock: number }[]).find(
            (product) => product.id === UpdateIds.variantBlue,
        );
        const stockResponse = await AdminApiContext.patch(`product/${UpdateIds.variantBlue}`, {
            data: { stock: blueVariant.stock },
        });
        expect(stockResponse.ok(), `restore stock: ${await stockResponse.text()}`).toBeTruthy();
    },
);

test(
    `Place an order in the Storefront after the update from ${process.env.SHOPWARE_UPDATE_FROM}.`,
    { tag: '@PostUpdate' },
    async ({
        ShopCustomer,
        ShopAdmin,
        TestDataService,
        DefaultSalesChannel,
        AdminApiContext,
        StorefrontProductDetail,
        StorefrontCheckoutFinish,
        AdminOrderDetail,
        Login,
        AddProductToCart,
        ProceedFromProductToCheckout,
        ConfirmTermsAndConditions,
        SelectPaymentMethod,
        SelectShippingMethod,
        SubmitOrder,
    }) => {
        // the updated shop shows the first run wizard again, which would cover the Administration
        const firstRunWizardResponse = await AdminApiContext.post('./_action/store/frw/finish');
        expect(firstRunWizardResponse.ok(), '/_action/store/frw/finish request failed').toBeTruthy();

        const product = await TestDataService.createBasicProduct();

        await ShopCustomer.attemptsTo(Login());
        await ShopCustomer.goesTo(StorefrontProductDetail.url(product));
        await ShopCustomer.attemptsTo(AddProductToCart(product));
        await ShopCustomer.attemptsTo(ProceedFromProductToCheckout());
        await ShopCustomer.attemptsTo(ConfirmTermsAndConditions());
        await ShopCustomer.attemptsTo(SelectPaymentMethod('Invoice'));
        await ShopCustomer.attemptsTo(SelectShippingMethod('Standard'));
        await ShopCustomer.attemptsTo(SubmitOrder());

        const orderId = StorefrontCheckoutFinish.getOrderId();
        TestDataService.addCreatedRecord('order', orderId);

        const orderResponse = await AdminApiContext.get(`order/${orderId}`);
        expect(orderResponse.ok(), `order/${orderId} request failed`).toBeTruthy();
        const order = (await orderResponse.json()) as { data: { orderNumber: string } };

        await ShopAdmin.goesTo(AdminOrderDetail.url(orderId));
        await ShopAdmin.expects(AdminOrderDetail.page.getByText(order.data.orderNumber).first()).toBeVisible();
        await ShopAdmin.expects(AdminOrderDetail.lineItem.filter({ hasText: product.translated.name })).toBeVisible();
        await ShopAdmin.expects(AdminOrderDetail.page.getByText(DefaultSalesChannel.customer.email).first()).toBeVisible();
    },
);
