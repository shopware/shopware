import {
    test,
    expect,
    waitForOrderAddressUpdate,
    waitForOrderVersion,
    waitForOrderVersionMerge,
} from '@fixtures/AcceptanceTest';

test(
    'Shop administrator should change an order shipping address on the order version.',
    { tag: '@Order' },
    async ({ ShopAdmin, IdProvider, TestDataService, AdminOrderDetail, DefaultSalesChannel }) => {
        const billingStreet = `Billing street ${IdProvider.getIdPair().uuid}`;
        const shippingStreet = `Shipping street ${IdProvider.getIdPair().uuid}`;
        const address = {
            firstName: 'Order',
            lastName: 'Address',
            city: 'Berlin',
            street: billingStreet,
            zipcode: '10115',
            countryId: DefaultSalesChannel.salesChannel.countryId,
            salutationId: DefaultSalesChannel.salesChannel.salutationId,
        };
        const customer = await TestDataService.createCustomer({
            firstName: address.firstName,
            lastName: address.lastName,
            defaultBillingAddress: address,
            defaultShippingAddress: { ...address },
        });
        await TestDataService.createCustomerAddress(customer, {
            firstName: address.firstName,
            lastName: address.lastName,
            street: shippingStreet,
            zipcode: address.zipcode,
            city: address.city,
            countryId: address.countryId,
            salutationId: address.salutationId,
        });
        const product = await TestDataService.createBasicProduct();
        const order = await TestDataService.createOrder([{ product, quantity: 1 }], customer);
        let versionId: string;

        await test.step('Open the order so the editor works on a new version.', async () => {
            const versionResponse = waitForOrderVersion(ShopAdmin.page, order.id);
            await ShopAdmin.goesTo(AdminOrderDetail.url(order.id, 'details'));

            const response = await versionResponse;
            expect(response.ok()).toBeTruthy();
            versionId = (await response.json()).versionId;
        });

        await test.step('Select the other customer address as the shipping address and save.', async () => {
            await ShopAdmin.expects(AdminOrderDetail.shippingAddressSelectionText).toContainText(billingStreet);

            const shippingSelect = AdminOrderDetail.shippingAddressCard.locator('.sw-select__selection');
            const shippingOption = AdminOrderDetail.shippingAddressOption(shippingStreet);
            await shippingSelect.focus();
            await shippingSelect.press('ArrowDown');
            if ((await shippingSelect.getAttribute('aria-expanded')) !== 'true') {
                await AdminOrderDetail.shippingAddressCard.locator('.sw-select__select-indicator-expand').click();
            }
            await ShopAdmin.expects(shippingSelect).toHaveAttribute('aria-expanded', 'true');
            // The result list is inside an overflow-hidden popover, so these rows stay hidden to Playwright.
            await ShopAdmin.expects(AdminOrderDetail.addNewAddressOption).toBeAttached({ timeout: 15000 });
            await AdminOrderDetail.shippingAddressInput.fill(shippingStreet);
            await ShopAdmin.expects(shippingOption).toBeAttached();
            await shippingOption.click({ force: true });
            await ShopAdmin.expects(AdminOrderDetail.shippingAddressSelectionText).toContainText(shippingStreet);

            const addressUpdate = waitForOrderAddressUpdate(ShopAdmin.page, order.id);
            const versionMerge = waitForOrderVersionMerge(ShopAdmin.page, versionId);
            await AdminOrderDetail.saveButton.click();

            const updateResponse = await addressUpdate;
            expect(updateResponse.ok()).toBeTruthy();
            expect(updateResponse.request().headers()['sw-version-id']).toBe(versionId);
            expect((await versionMerge).ok()).toBeTruthy();
        });

        await test.step('The order detail shows the new shipping address and keeps the billing address.', async () => {
            const billingAddressText = AdminOrderDetail.page
                .locator('.sw-order-detail-details__billing-address')
                .locator('.sw-single-select__selection-text');

            await ShopAdmin.expects(billingAddressText).toContainText(billingStreet);
            await ShopAdmin.expects(AdminOrderDetail.shippingAddressSelectionText).toContainText(shippingStreet);
        });

        await test.step('Verify the saved order uses the new shipping address and keeps the billing address.', async () => {
            const storedOrder = await TestDataService.getOrderWithAddresses(order.id);
            const [delivery] = storedOrder.deliveries;

            expect(storedOrder.billingAddress.street).toBe(billingStreet);
            expect(delivery.shippingOrderAddress.street).toBe(shippingStreet);
            expect(delivery.shippingOrderAddressId).not.toBe(storedOrder.billingAddressId);
        });
    },
);
