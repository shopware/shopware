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
        delete window.controllerName;
        delete window.actionName;
        delete window.activeRoute;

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

    test('passes controllerName, actionName and activeRoute to event supports', () => {
        Object.defineProperty(document, 'cookie', {
            writable: true,
            value: 'google-analytics-enabled=1',
        });

        window.controllerName = 'product';
        window.actionName = 'index';
        window.activeRoute = 'frontend.custom.page';

        const plugin = new GoogleAnalyticsPlugin(document);
        const supportedEvent = {
            supports: jest.fn(() => true),
            execute: jest.fn(),
        };
        const unsupportedEvent = {
            supports: jest.fn(() => false),
            execute: jest.fn(),
        };

        plugin.events = [supportedEvent, unsupportedEvent];
        plugin.handleEvents();

        expect(supportedEvent.supports).toHaveBeenCalledWith('product', 'index', 'frontend.custom.page');
        expect(supportedEvent.execute).toHaveBeenCalledTimes(1);
        expect(unsupportedEvent.supports).toHaveBeenCalledWith('product', 'index', 'frontend.custom.page');
        expect(unsupportedEvent.execute).not.toHaveBeenCalled();
    });
});
