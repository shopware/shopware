import { test, expect } from '@fixtures/AcceptanceTest';
import { getStorefrontContext, placeStoreApiOrder } from '@helpers/update/seed';
import { readUpdateEntities, readUpdateSnapshot } from '@helpers/update/snapshot';
import type { UpdateSnapshot } from '@helpers/update/snapshot';
import type { AdminApiContext } from '@helpers/update/api';

type OrderSnapshot = Record<string, unknown> & { id: string; orderNumber: string; amountNet: number };

// the order's own identity differs between two orders of the same cart
const withoutIdentity = (order: OrderSnapshot) => ({ ...order, id: undefined, orderNumber: undefined });

// With PROPORTIONAL_CART_TAXES, part of the 6.8 major flag, the percentage promotion scales the product taxes
// instead of recalculating them, which can move the net amount of an order by a cent.
const NET_AMOUNT_PRECISION = process.env.SHOPWARE_UPDATE_MAJOR === '1' ? 1 : 2;

// The post-update order lowers the stock of the blue variant: remove the order and restore the stock,
// so the comparison can run again on the same shop.
async function removeReorder(api: AdminApiContext, snapshot: UpdateSnapshot, orderId?: string): Promise<void> {
    if (orderId) {
        const deleteResponse = await api.delete(`order/${orderId}`);
        expect.soft(deleteResponse.ok(), `delete order: ${await deleteResponse.text()}`).toBeTruthy();
    }

    const blueVariant = (snapshot.entities.products as { id: string; stock: number }[]).find(
        (product) => product.id === snapshot.seed.ids.variantBlue,
    );
    const stockResponse = await api.patch(`product/${snapshot.seed.ids.variantBlue}`, {
        data: { stock: blueVariant.stock },
    });
    expect(stockResponse.ok(), `restore stock: ${await stockResponse.text()}`).toBeTruthy();
}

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

        await test.step('Compare the seeded entities with the snapshot', async () => {
            const after = await readUpdateEntities(AdminApiContext, snapshot.seed, snapshot.orderId);

            for (const [name, before] of Object.entries(snapshot.entities)) {
                expect.soft(after[name], `${name} after the update from ${snapshot.sourceVersion}`).toEqual(before);
            }
        });

        let orderId: string | undefined;
        try {
            await test.step('The customer created before the update orders the variant through the Store API', async () => {
                const context = await getStorefrontContext(AdminApiContext, snapshot.salesChannelId);
                orderId = await placeStoreApiOrder(context, snapshot.seed);
                const order = (await readUpdateEntities(AdminApiContext, snapshot.seed, orderId)).order as OrderSnapshot;
                const expected = snapshot.entities.order as OrderSnapshot;

                expect(order.amountNet).toBeCloseTo(expected.amountNet, NET_AMOUNT_PRECISION);
                expect({ ...withoutIdentity(order), amountNet: undefined }).toEqual({
                    ...withoutIdentity(expected),
                    amountNet: undefined,
                });
            });
        } finally {
            await test.step('Remove the order and restore the stock of the blue variant', async () => {
                await removeReorder(AdminApiContext, snapshot, orderId);
            });
        }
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
        // the summary header of the general tab shows "<order number> - <customer> (<email>)"
        const summaryHeader = AdminOrderDetail.page.locator('.sw-order-general-info__summary-main-header');
        await ShopAdmin.expects(summaryHeader).toContainText(order.data.orderNumber);
        await ShopAdmin.expects(summaryHeader).toContainText(DefaultSalesChannel.customer.email);
        await ShopAdmin.expects(AdminOrderDetail.lineItem.filter({ hasText: product.translated.name })).toBeVisible();
    },
);
