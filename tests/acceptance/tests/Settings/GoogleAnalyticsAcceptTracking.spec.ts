import { test } from '@fixtures/AcceptanceTest';

test(
    'As a shop customer, I want to accept Google Analytics tracking via the basic cookie consent banner in the storefront.',
    {
        tag: [
            '@Settings',
            '@Storefront',
        ],
    },
    async ({ ShopCustomer, StorefrontHome, TestDataService, DefaultSalesChannel }) => {
        await test.step('Configure sales channel analytics and verify cookie banner visibility on the home page', async () => {
            const salesChannelAnalytics = await TestDataService.createSalesChannelAnalytics();
            await TestDataService.assignSalesChannelAnalytics(DefaultSalesChannel.salesChannel.id, salesChannelAnalytics.id);

            await ShopCustomer.goesTo(StorefrontHome.url());
            await ShopCustomer.expects(StorefrontHome.consentCookieBannerContainer).toBeVisible();
        });

        await test.step('Enable Google Analytics and marketing tracking via cookie settings', async () => {
            await ShopCustomer.presses(StorefrontHome.consentConfigureButton);
            await ShopCustomer.expects(
                StorefrontHome.consentDialog.locator('[data-cookie="google-analytics-enabled"]'),
            ).toBeAttached();
            await ShopCustomer.expects(
                StorefrontHome.consentDialog.locator('[data-cookie="google-ads-enabled"]'),
            ).toBeAttached();
            await ShopCustomer.presses(StorefrontHome.consentDialogStatisticsCheckbox);
            await ShopCustomer.presses(StorefrontHome.consentDialogMarketingdCheckbox);
            await ShopCustomer.presses(StorefrontHome.consentDialogSaveButton);

            // Wait for banner to disappear after saving, which indicates cookies are processed
            await ShopCustomer.expects(StorefrontHome.consentCookieBannerContainer).not.toBeVisible();
        });

        await test.step('Verify tracking cookies are set correctly after consent', async () => {
            // Poll for cookie preference to be set (handles async cookie setting)
            await ShopCustomer.expects
                .poll(async () => {
                    const cookies = await StorefrontHome.page.context().cookies();
                    return cookies.find((c) => c.name === 'cookie-preference')?.value;
                })
                .toBe('1');

            const allCookies = await StorefrontHome.page.context().cookies();
            const cookiePreference = allCookies.find((c) => c.name === 'cookie-preference');
            ShopCustomer.expects(cookiePreference).toBeDefined();
            ShopCustomer.expects(cookiePreference?.value).toEqual('1');

            // The analytics cookies are set by client-side JS, so poll for them
            for (const name of ['google-analytics-enabled', 'google-ads-enabled']) {
                await ShopCustomer.expects
                    .poll(async () => {
                        const cookies = await StorefrontHome.page.context().cookies();
                        return cookies.find((c) => c.name === name)?.value;
                    })
                    .toBe('1');
            }
        });

        await test.step('Verify tracking cookies persist after page reload', async () => {
            await StorefrontHome.page.reload({ waitUntil: 'commit' });

            const allCookies = await StorefrontHome.page.context().cookies();

            // Verify cookie preference persists
            const cookiePreference = allCookies.find((c) => c.name === 'cookie-preference');
            ShopCustomer.expects(cookiePreference).toBeDefined();
            ShopCustomer.expects(cookiePreference?.value).toEqual('1');

            // Verify analytics cookies persist
            ShopCustomer.expects(allCookies.find((c) => c.name === 'google-analytics-enabled')?.value).toEqual('1');
            ShopCustomer.expects(allCookies.find((c) => c.name === 'google-ads-enabled')?.value).toEqual('1');

            await ShopCustomer.expects(StorefrontHome.consentCookieBannerContainer).not.toBeVisible();
        });
    },
);
