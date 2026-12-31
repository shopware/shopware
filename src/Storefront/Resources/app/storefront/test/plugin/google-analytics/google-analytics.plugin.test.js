import CookieStorageHelper from 'src/helper/storage/cookie-storage.helper';
import { COOKIE_CONFIGURATION_UPDATE } from 'src/plugin/cookie/cookie-configuration.plugin';
import AddPaymentInfoEvent from 'src/plugin/google-analytics/events/add-payment-info.event';
import AddShippingInfoEvent from 'src/plugin/google-analytics/events/add-shipping-info.event';
import AddShippingInfoOnRegisterEvent from 'src/plugin/google-analytics/events/add-shipping-info-on-register.event';
import AddToCartEvent from 'src/plugin/google-analytics/events/add-to-cart.event';
import AddToCartByNumberEvent from 'src/plugin/google-analytics/events/add-to-cart-by-number.event';
import AddToWishlistEvent from 'src/plugin/google-analytics/events/add-to-wishlist.event';
import BeginCheckoutEvent from 'src/plugin/google-analytics/events/begin-checkout.event';
import BeginCheckoutOnCartEvent from 'src/plugin/google-analytics/events/begin-checkout-on-cart.event';
import LoginEvent from 'src/plugin/google-analytics/events/login.event';
import PurchaseEvent from 'src/plugin/google-analytics/events/purchase.event';
import RemoveFromCartEvent from 'src/plugin/google-analytics/events/remove-from-cart.event';
import RemoveFromWishlistEvent from 'src/plugin/google-analytics/events/remove-from-wishlist.event';
import SearchAjaxEvent from 'src/plugin/google-analytics/events/search-ajax.event';
import SelectItemEvent from 'src/plugin/google-analytics/events/select-item.event';
import SignUpEvent from 'src/plugin/google-analytics/events/sign-up.event';
import ViewCartEvent from 'src/plugin/google-analytics/events/view-cart.event';
import ViewItemEvent from 'src/plugin/google-analytics/events/view-item.event';
import ViewItemListEvent from 'src/plugin/google-analytics/events/view-item-list.event';
import ViewSearchResultsEvent from 'src/plugin/google-analytics/events/view-search-results';
import GoogleAnalyticsPlugin from 'src/plugin/google-analytics/google-analytics.plugin';

describe('plugin/google-analytics/google-analytics.plugin', () => {
    let originalCookieDescriptor;

    beforeEach(() => {
        originalCookieDescriptor = Object.getOwnPropertyDescriptor(Document.prototype, 'cookie') ||
            Object.getOwnPropertyDescriptor(HTMLDocument.prototype, 'cookie');

        window.useDefaultCookieConsent = true;
        window.gtag = jest.fn();
        window.gtagTrackingId = 'GA-12345-6';
        window.gtagURL = `https://www.googletagmanager.com/gtag/js?id=${window.gtagTrackingId}`;
        window.gtagConfig = {
            'anonymize_ip': '1',
            'cookie_domain': 'none',
            'cookie_prefix': '_swag_ga',
        };

        document.$emitter.unsubscribe(COOKIE_CONFIGURATION_UPDATE);
    });

    afterEach(() => {
        if (originalCookieDescriptor) {
            Object.defineProperty(document, 'cookie', originalCookieDescriptor);
        }

        document.head.innerHTML = '';
        window.localStorage.clear();
        window.sessionStorage.clear();
        window.history.replaceState({}, '', '/');

        jest.clearAllMocks();
        window.gtag.mockRestore();
    });

    test('initialize Google Analytics plugin', () => {
        expect(new GoogleAnalyticsPlugin(document)).toBeInstanceOf(GoogleAnalyticsPlugin);
    });

    test('starts Google Analytics when allowance cookie is set', () => {
        // Set the Google Analytics cookie
        Object.defineProperty(document, 'cookie', {
            writable: true,
            value: 'google-analytics-enabled=1',
        });

        const startGoogleAnalyticsSpy = jest.spyOn(GoogleAnalyticsPlugin.prototype, 'startGoogleAnalytics');
        new GoogleAnalyticsPlugin(document);

        expect(startGoogleAnalyticsSpy).toHaveBeenCalledTimes(1);

        // Verify gtag is called with expected parameters from window object
        expect(window.gtag).toHaveBeenCalledTimes(2);
        expect(window.gtag).toHaveBeenCalledWith('js', expect.any(Date));
        expect(window.gtag).toHaveBeenCalledWith('config', window.gtagTrackingId, window.gtagConfig);

        // Verify the tag manager script is injected into the <head> with correct src
        expect(document.getElementsByTagName('script')[0].src).toBe(window.gtagURL);
    });

    test('starts Google Analytics when only the Google Ads cookie is set', () => {
        // Set only the Google Ads cookie, without the analytics cookie
        Object.defineProperty(document, 'cookie', {
            writable: true,
            value: 'google-ads-enabled=1',
        });

        const startGoogleAnalyticsSpy = jest.spyOn(GoogleAnalyticsPlugin.prototype, 'startGoogleAnalytics');
        new GoogleAnalyticsPlugin(document);

        expect(startGoogleAnalyticsSpy).toHaveBeenCalledTimes(1);

        // Verify the tag manager script is injected into the <head>
        expect(document.getElementsByTagName('script')[0].src).toBe(window.gtagURL);
    });

    test('starts Google Analytics when both the Google Analytics and Google Ads cookies are set', () => {
        Object.defineProperty(document, 'cookie', {
            writable: true,
            value: 'google-analytics-enabled=1; google-ads-enabled=1',
        });

        const startGoogleAnalyticsSpy = jest.spyOn(GoogleAnalyticsPlugin.prototype, 'startGoogleAnalytics');
        new GoogleAnalyticsPlugin(document);

        expect(startGoogleAnalyticsSpy).toHaveBeenCalledTimes(1);

        expect(window.gtag).toHaveBeenCalledTimes(2);
        expect(window.gtag).toHaveBeenCalledWith('js', expect.any(Date));
        expect(window.gtag).toHaveBeenCalledWith('config', window.gtagTrackingId, window.gtagConfig);

        expect(document.getElementsByTagName('script')[0].src).toBe(window.gtagURL);
    });

    test('does not inject Google Analytics script when allowance cookie is not set', () => {
        // No cookie is set before the plugin is initialized
        new GoogleAnalyticsPlugin(document);

        // Verify gtag is not called
        expect(window.gtag).not.toHaveBeenCalled();

        // Verify that no analytics <script> is injected
        expect(document.getElementsByTagName('script').length).toBe(0);
    });

    test('registers all default Google Analytics events allowance cookie is set', () => {
        // Set the Google Analytics cookie
        Object.defineProperty(document, 'cookie', {
            writable: true,
            value: 'google-analytics-enabled=1',
        });

        const googleAnalyticsPlugin = new GoogleAnalyticsPlugin(document);

        // Verify all default events are registered by checking instance types
        // We use instanceof checks because some events have internal state that changes after execution
        const expectedEventTypes = [
            AddPaymentInfoEvent,
            AddShippingInfoEvent,
            AddShippingInfoOnRegisterEvent,
            AddToCartEvent,
            AddToCartByNumberEvent,
            BeginCheckoutEvent,
            BeginCheckoutOnCartEvent,
            LoginEvent,
            PurchaseEvent,
            RemoveFromCartEvent,
            SearchAjaxEvent,
            SelectItemEvent,
            SignUpEvent,
            ViewItemEvent,
            ViewItemListEvent,
            ViewSearchResultsEvent,
            AddToWishlistEvent,
            RemoveFromWishlistEvent,
            ViewCartEvent,
        ];

        expect(googleAnalyticsPlugin.events).toHaveLength(expectedEventTypes.length);

        expectedEventTypes.forEach((EventType, index) => {
            expect(googleAnalyticsPlugin.events[index]).toBeInstanceOf(EventType);
        });
    });

    test('saving the cookie preferences again keeps a single set of events', () => {
        Object.defineProperty(document, 'cookie', {
            writable: true,
            value: 'google-analytics-enabled=1',
        });

        const plugin = new GoogleAnalyticsPlugin(document);
        const events = plugin.events;
        const scripts = document.head.querySelectorAll('script').length;

        // a second set of events would add a second document listener for every interaction
        document.$emitter.publish(COOKIE_CONFIGURATION_UPDATE, { 'google-analytics-enabled': true });

        expect(plugin.events).toBe(events);
        expect(document.head.querySelectorAll('script')).toHaveLength(scripts);
    });

    test('granting consent again re-enables the events of the first start', () => {
        Object.defineProperty(document, 'cookie', {
            writable: true,
            value: 'google-analytics-enabled=1',
        });

        const plugin = new GoogleAnalyticsPlugin(document);

        document.$emitter.publish(COOKIE_CONFIGURATION_UPDATE, { 'google-analytics-enabled': false });
        expect(plugin.events.every(event => !event.active)).toBe(true);

        document.$emitter.publish(COOKIE_CONFIGURATION_UPDATE, { 'google-analytics-enabled': true });
        expect(plugin.events.every(event => event.active)).toBe(true);
    });

    test.each([
        ['google-ads-enabled', 'google-analytics-enabled'],
        ['google-analytics-enabled', 'google-ads-enabled'],
    ])('keeps the events active when only %s is revoked and %s is still accepted', (revoked, accepted) => {
        Object.defineProperty(document, 'cookie', {
            writable: true,
            value: `${accepted}=1`,
        });

        const plugin = new GoogleAnalyticsPlugin(document);

        // the update only contains the cookies that changed
        document.$emitter.publish(COOKIE_CONFIGURATION_UPDATE, { [revoked]: false });

        expect(plugin.events.every(event => event.active)).toBe(true);
    });

    test('removes the Google Analytics cookies when only analytics is revoked and ads is still accepted', () => {
        Object.defineProperty(document, 'cookie', {
            writable: true,
            value: 'google-ads-enabled=1; _swag_ga_ga=GA1.1.1',
        });
        const removeItemSpy = jest.spyOn(CookieStorageHelper, 'removeItem');

        new GoogleAnalyticsPlugin(document);
        document.$emitter.publish(COOKIE_CONFIGURATION_UPDATE, { 'google-analytics-enabled': false });

        expect(removeItemSpy).toHaveBeenCalledWith('_swag_ga_ga');
    });

    test('removes the Google Analytics cookies when the last consent is revoked', () => {
        Object.defineProperty(document, 'cookie', {
            writable: true,
            value: '_swag_ga_ga=GA1.1.1',
        });
        const removeItemSpy = jest.spyOn(CookieStorageHelper, 'removeItem');

        new GoogleAnalyticsPlugin(document);
        document.$emitter.publish(COOKIE_CONFIGURATION_UPDATE, { 'google-ads-enabled': false });

        expect(removeItemSpy).toHaveBeenCalledWith('_swag_ga_ga');
    });

    test('keeps the Google Analytics cookies when the update does not revoke analytics', () => {
        Object.defineProperty(document, 'cookie', {
            writable: true,
            value: '_swag_ga_ga=GA1.1.1',
        });
        const removeItemSpy = jest.spyOn(CookieStorageHelper, 'removeItem');

        new GoogleAnalyticsPlugin(document);
        document.$emitter.publish(COOKIE_CONFIGURATION_UPDATE, { 'google-ads-enabled': true });

        expect(removeItemSpy).not.toHaveBeenCalled();
    });

    test('starts Google Analytics via cookie update event when only the Google Ads cookie is accepted', () => {
        new GoogleAnalyticsPlugin(document);

        const startGoogleAnalyticsSpy = jest.spyOn(GoogleAnalyticsPlugin.prototype, 'startGoogleAnalytics');

        document.$emitter.publish(COOKIE_CONFIGURATION_UPDATE, {
            'google-ads-enabled': true,
        });

        expect(startGoogleAnalyticsSpy).toHaveBeenCalledTimes(1);
    });

    test('does not start or disable Google Analytics via cookie update event when neither GA cookie is in the update', () => {
        new GoogleAnalyticsPlugin(document);

        const startGoogleAnalyticsSpy = jest.spyOn(GoogleAnalyticsPlugin.prototype, 'startGoogleAnalytics');
        const removeCookiesSpy = jest.spyOn(GoogleAnalyticsPlugin.prototype, 'removeCookies');
        const disableEventsSpy = jest.spyOn(GoogleAnalyticsPlugin.prototype, 'disableEvents');

        document.$emitter.publish(COOKIE_CONFIGURATION_UPDATE, {
            'some-other-cookie': true,
        });

        expect(startGoogleAnalyticsSpy).not.toHaveBeenCalled();
        expect(removeCookiesSpy).not.toHaveBeenCalled();
        expect(disableEventsSpy).not.toHaveBeenCalled();
    });

    test('does not start or disable Google Analytics via cookie update event when both GA cookie values are undefined', () => {
        new GoogleAnalyticsPlugin(document);

        const startGoogleAnalyticsSpy = jest.spyOn(GoogleAnalyticsPlugin.prototype, 'startGoogleAnalytics');
        const removeCookiesSpy = jest.spyOn(GoogleAnalyticsPlugin.prototype, 'removeCookies');
        const disableEventsSpy = jest.spyOn(GoogleAnalyticsPlugin.prototype, 'disableEvents');

        document.$emitter.publish(COOKIE_CONFIGURATION_UPDATE, {});

        expect(startGoogleAnalyticsSpy).not.toHaveBeenCalled();
        expect(removeCookiesSpy).not.toHaveBeenCalled();
        expect(disableEventsSpy).not.toHaveBeenCalled();
    });

    test('sets the correct google consent when cookie update event is fired', () => {
        // Set the Google Analytics cookie
        Object.defineProperty(document, 'cookie', {
            writable: true,
            value: 'google-analytics-enabled=1',
        });

        new GoogleAnalyticsPlugin(document);

        // Simulate cookie update event
        document.$emitter.publish(COOKIE_CONFIGURATION_UPDATE, {
            'google-analytics-enabled': true,
            'google-ads-enabled': true,
        });

        // Verify gtag consent update is called with expected parameters
        expect(window.gtag).toHaveBeenNthCalledWith(3, 'consent', 'update', {
            'ad_user_data': 'granted',
            'ad_personalization': 'granted',
            'ad_storage': 'granted',
            'analytics_storage': 'granted',
        });
    });

    test('does not store gclid and clears stale gclid before consent is granted', () => {
        window.salesChannelId = 'sc-123';
        window.sessionStorage.setItem('google-analytics-sc-123-gclid', 'stale-gclid');
        window.history.replaceState({}, '', '/?gclid=test-gclid-123');

        new GoogleAnalyticsPlugin(document);

        expect(window.sessionStorage.getItem('google-analytics-sc-123-gclid')).toBeNull();
        expect(window.gtagConfig.page_location).toBeUndefined();
    });

    test('stores gclid and sets page_location when consent is granted via cookie update', () => {
        window.salesChannelId = 'sc-123';
        window.history.replaceState({}, '', '/?gclid=test-gclid-123');

        new GoogleAnalyticsPlugin(document);

        document.$emitter.publish(COOKIE_CONFIGURATION_UPDATE, {
            'google-analytics-enabled': true,
        });

        expect(window.sessionStorage.getItem('google-analytics-sc-123-gclid')).toBe('test-gclid-123');
        expect(window.gtagConfig.page_location).toBe('http://localhost/?gclid=test-gclid-123');
        expect(window.gtag).toHaveBeenCalledWith('config', window.gtagTrackingId, expect.objectContaining({
            page_location: 'http://localhost/?gclid=test-gclid-123',
        }));
    });

    test('removes stored gclid and page_location when consent is revoked', () => {
        window.salesChannelId = 'sc-123';
        window.history.replaceState({}, '', '/?gclid=test-gclid-123');
        Object.defineProperty(document, 'cookie', {
            writable: true,
            value: 'google-analytics-enabled=1',
        });

        new GoogleAnalyticsPlugin(document);

        expect(window.sessionStorage.getItem('google-analytics-sc-123-gclid')).toBe('test-gclid-123');
        expect(window.gtagConfig.page_location).toBe('http://localhost/?gclid=test-gclid-123');

        document.$emitter.publish(COOKIE_CONFIGURATION_UPDATE, {
            'google-analytics-enabled': false,
            'google-ads-enabled': false,
        });

        expect(window.sessionStorage.getItem('google-analytics-sc-123-gclid')).toBeNull();
        expect(window.gtagConfig.page_location).toBeUndefined();
    });

    describe('stored gclid', () => {
        beforeEach(() => {
            window.salesChannelId = 'sc-123';
            window.useDefaultCookieConsent = false;
        });

        function visit(url) {
            window.history.replaceState({}, '', url);
            delete window.gtagConfig.page_location;
            new GoogleAnalyticsPlugin(document);

            return window.gtagConfig.page_location;
        }

        test('is added to the following pages of the same browser session', () => {
            visit('/?gclid=ad-click');

            expect(visit('/checkout')).toBe('http://localhost/checkout?gclid=ad-click');
        });

        test('is not kept for later browser sessions', () => {
            visit('/?gclid=ad-click');
            window.sessionStorage.clear();

            expect(visit('/')).toBeUndefined();
        });

        test('from an older version is removed from the local storage', () => {
            window.localStorage.setItem('google-analytics-sc-123-gclid', 'old-click');

            expect(visit('/')).toBeUndefined();
            expect(window.localStorage.getItem('google-analytics-sc-123-gclid')).toBeNull();
        });

        test.each(['utm_source=newsletter', 'gbraid=new-click', 'wbraid=new-click'])('is dropped when the visitor returns with %s', (query) => {
            visit('/?gclid=ad-click');

            expect(visit(`/?${query}`)).toBeUndefined();
            expect(visit('/checkout')).toBeUndefined();
        });

        test('is replaced by the gclid of a new ad click', () => {
            visit('/?gclid=ad-click');
            visit('/?gclid=new-click&utm_source=google');

            expect(visit('/checkout')).toBe('http://localhost/checkout?gclid=new-click');
        });
    });
});
