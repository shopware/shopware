import { test, expect } from '@fixtures/AcceptanceTest';

const AGENTIC_COMMERCE_TYPE_ID = '5e29f9890c4d4d519a1c7f9d5c24b7c1';
interface ShopwareBundleConfig {
    SwagAgenticCommerce?: unknown;
    SwagExtensionStore?: unknown;
}

interface ShopwareContextConfig {
    Shopware?: {
        Context?: {
            app?: {
                config?: {
                    bundles?: ShopwareBundleConfig;
                };
            };
        };
    };
}

test(
    'Agentic Commerce sales channel detail page shows deprecation banner when SwagAgenticCommerce is not installed, and clicking the install button causes no JS error',
    {
        tag: [
            '@SalesChannel',
            '@AgenticCommerce',
        ],
    },
    async ({ ShopAdmin, TestDataService, page, InstanceMeta }) => {
        test.skip(
            InstanceMeta.features['V6_8_0_0'],
            'The Agentic Commerce deprecation banner is removed when the 6.8 flag is active.',
        );

        // Create an Agentic Commerce sales channel
        const sc = TestDataService.defaultSalesChannel as unknown as {
            paymentMethodId: string;
            shippingMethodId: string;
        };
        const response = await TestDataService.AdminApiClient.post('sales-channel?_response=detail', {
            data: {
                name: `Agentic Commerce Test ${Date.now()}`,
                typeId: AGENTIC_COMMERCE_TYPE_ID,
                languageId: TestDataService.defaultLanguageId,
                currencyId: TestDataService.defaultCurrencyId,
                navigationCategoryId: TestDataService.defaultCategoryId,
                customerGroupId: TestDataService.defaultCustomerGroupId,
                paymentMethodId: sc.paymentMethodId,
                shippingMethodId: sc.shippingMethodId,
                countryId: TestDataService.defaultCountryId,
                accessKey: `ACTEST${Math.random().toString(36).substring(2, 11).toUpperCase()}`,
                currencies: [{ id: TestDataService.defaultCurrencyId }],
                languages: [{ id: TestDataService.defaultLanguageId }],
                countries: [{ id: TestDataService.defaultCountryId }],
                paymentMethods: [{ id: sc.paymentMethodId }],
                shippingMethods: [{ id: sc.shippingMethodId }],
            },
        });
        expect(
            response.ok(),
            `Failed to create Agentic Commerce sales channel (${response.status()}): ${await response.text()}`,
        ).toBeTruthy();
        const responseData = await response.json();
        const salesChannelId = (responseData.data as { id: string }).id;

        TestDataService.addCreatedRecord('sales-channel', salesChannelId);

        await ShopAdmin.goesTo(`/admin#/sw/sales/channel/detail/${salesChannelId}/base`);

        const pluginInstalled = await page.evaluate(() => {
            const shopware = (globalThis as ShopwareContextConfig).Shopware;
            return !!shopware?.Context?.app?.config?.bundles?.SwagAgenticCommerce;
        });

        const deprecationBanner = page.locator('.sw-sales-channel-detail__agentic-commerce-deprecation-banner');

        // eslint-disable-next-line playwright/no-conditional-in-test -- the banner is only shown without the plugin
        if (!pluginInstalled) {
            await test.step('deprecation banner is visible', async () => {
                await ShopAdmin.expects(deprecationBanner).toBeVisible();
            });

            await test.step('clicking the install button always navigates somewhere', async () => {
                const extensionStoreDetailExists = await page.evaluate(() => {
                    const shopware = (globalThis as ShopwareContextConfig).Shopware;
                    return !!shopware?.Context?.app?.config?.bundles?.SwagExtensionStore;
                });

                const pageErrors: string[] = [];
                page.on('pageerror', (err: Error) => {
                    if (err.name !== 'AxiosError') {
                        pageErrors.push(`${err.name}: ${err.message}`);
                    }
                });

                await deprecationBanner.getByRole('button', { name: 'Install extension', exact: true }).click();

                // eslint-disable-next-line playwright/no-conditional-in-test -- the target depends on the installed extensions
                if (extensionStoreDetailExists) {
                    // SwagExtensionStore installed: should navigate to the plugin's detail page
                    await ShopAdmin.expects(page).toHaveURL(/sw\/extension\/store\/detail\/21761/);
                } else {
                    // SwagExtensionStore not installed: should navigate to the landing page to install it first
                    await ShopAdmin.expects(page).toHaveURL(/sw\/extension\/store/);
                }

                ShopAdmin.expects(pageErrors, 'Unexpected JS errors after button click').toEqual([]);
            });
        } else {
            await test.step('banner is hidden when plugin is installed', async () => {
                await ShopAdmin.expects(deprecationBanner).not.toBeVisible();
            });
        }
    },
);
