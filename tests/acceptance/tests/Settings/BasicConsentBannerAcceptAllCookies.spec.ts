import { test } from '@fixtures/AcceptanceTest';

test('As a shop customer, I want to use an "Accept All Cookies" button in the basic cookie consent banner in the storefront.', { tag: ['@Settings', '@Storefront'] }, async ({
    ShopCustomer,
    StorefrontHome,
    TestDataService,
    InstanceMeta,
}) => {
    test.skip(InstanceMeta.isSaaS, 'Cache invalidation does not happen immediately on SaaS');

    await test.step('Enable "Accept All Cookies" button in system configuration', async () => {
        await TestDataService.setSystemConfig({ 'core.basicInformation.acceptAllCookies': true });
    });

    await test.step('Navigate to the homepage and verify cookie consent banner', async () => {
        await ShopCustomer.goesTo(StorefrontHome.url());
        await ShopCustomer.expects(StorefrontHome.consentCookieBannerContainer).toBeVisible();
        await ShopCustomer.expects(StorefrontHome.consentAcceptAllCookiesButton).toBeVisible();
    });

    await test.step('Click "Accept All Cookies" and verify the cookie preference is saved', async () => {
        await ShopCustomer.presses(StorefrontHome.consentAcceptAllCookiesButton);
        // The storefront first loads the cookie groups (`/cookie/offcanvas`), then stores all cookies and only then hides the banner.
        await ShopCustomer.expects(StorefrontHome.consentCookieBannerContainer).not.toBeVisible();
        const allCookies = await StorefrontHome.page.context().cookies();
        const cookiePreference = allCookies.find((cookie) => cookie.name === 'cookie-preference');
        ShopCustomer.expects(cookiePreference?.value).toEqual('1');
    });

    await test.step('Reload page and verify additional cookies are set', async () => {
        await StorefrontHome.page.reload();
        const allCookies = await StorefrontHome.page.context().cookies();
        // One entry per cookie of the default cookie groups, incl. the separate `vimeo-video` cookie.
        ShopCustomer.expects(allCookies.length).toEqual(5);
    });

    await test.step('Verify cookie consent banner is no longer visible', async () => {
        await ShopCustomer.expects(StorefrontHome.consentCookieBannerContainer).not.toBeVisible();
    });
});