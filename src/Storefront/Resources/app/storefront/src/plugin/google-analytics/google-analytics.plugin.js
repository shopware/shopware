import CookieStorageHelper from 'src/helper/storage/cookie-storage.helper';
import SessionStorage from 'src/helper/storage/session-storage.helper';
import Storage from 'src/helper/storage/storage.helper';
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
import Plugin from 'src/plugin-system/plugin.class';

/**
 * @package buyers-experience
 */
export default class GoogleAnalyticsPlugin extends Plugin
{
    init() {
        this.cookieEnabledName = 'google-analytics-enabled';
        this.cookieAdsEnabledName = 'google-ads-enabled';
        this.storage = SessionStorage;

        // Older versions kept the gclid in the local storage without an expiry
        Storage.removeItem(this._getGclidStorageKey());

        this.handleCookieChangeEvent();

        if (window.useDefaultCookieConsent
            && !CookieStorageHelper.getItem(this.cookieEnabledName)
            && !CookieStorageHelper.getItem(this.cookieAdsEnabledName)) {
            this.storage.removeItem(this._getGclidStorageKey());
            return;
        }

        this.startGoogleAnalytics();
    }

    startGoogleAnalytics() {
        this.handleTrackingLocation();

        // Saving the cookie preferences again with analytics or ads enabled runs this once more. The
        // events of the first start still listen, so registering a second set would report every
        // interaction twice. They are only switched back on, in case consent was revoked meanwhile.
        if (this.events) {
            this.enableEvents();

            return;
        }

        const gtmScript = document.createElement('script');
        gtmScript.src = window.gtagURL;
        document.head.append(gtmScript);

        gtag('js', new Date());
        gtag('config', window.gtagTrackingId, window.gtagConfig);

        /** @deprecated tag:v6.8.0 - Will be removed, use activeRoute instead. */
        this.controllerName = window.controllerName;

        /** @deprecated tag:v6.8.0 - Will be removed, use activeRoute instead. */
        this.actionName = window.actionName;

        this.activeRoute = window.activeRoute;
        this.events = [];

        this.registerDefaultEvents();
        this.handleEvents();
    }

    handleTrackingLocation() {
        this.trackingUrl = new URL(window.location.href);

        // The stored click must not be reported together with a newer campaign
        if (['utm_source', 'gbraid', 'wbraid'].some(param => this.trackingUrl.searchParams.has(param))) {
            this.storage.removeItem(this._getGclidStorageKey());
        }

        const gclid = this.trackingUrl.searchParams.get('gclid');
        if (gclid) {
            this.storage.setItem(
                this._getGclidStorageKey(),
                gclid,
            );
        } else if (this.storage.getItem(this._getGclidStorageKey())) {
            this.trackingUrl.searchParams.set(
                'gclid',
                this.storage.getItem(this._getGclidStorageKey()),
            );
        }

        if (this.trackingUrl.searchParams.get('gclid')) {
            window.gtagConfig.page_location = this.trackingUrl.toString();
        }
    }

    handleEvents() {
        this.events.forEach(event => {
            if (!event.supports(this.controllerName, this.actionName, this.activeRoute)) {
                return;
            }

            event.execute();
        });
    }

    registerDefaultEvents() {
        this.registerEvent(AddPaymentInfoEvent);
        this.registerEvent(AddShippingInfoEvent);
        this.registerEvent(AddShippingInfoOnRegisterEvent);
        this.registerEvent(AddToCartEvent);
        this.registerEvent(AddToCartByNumberEvent);
        this.registerEvent(BeginCheckoutEvent);
        this.registerEvent(BeginCheckoutOnCartEvent);
        this.registerEvent(LoginEvent);
        this.registerEvent(PurchaseEvent);
        this.registerEvent(RemoveFromCartEvent);
        this.registerEvent(SearchAjaxEvent);
        this.registerEvent(SelectItemEvent);
        this.registerEvent(SignUpEvent);
        this.registerEvent(ViewItemEvent);
        this.registerEvent(ViewItemListEvent);
        this.registerEvent(ViewSearchResultsEvent);
        this.registerEvent(AddToWishlistEvent);
        this.registerEvent(RemoveFromWishlistEvent);
        this.registerEvent(ViewCartEvent);
    }

    /**
     * @param { AnalyticsEvent } event
     */
    registerEvent(event) {
        this.events.push(new event());
    }

    handleCookieChangeEvent() {
        document.$emitter.subscribe(COOKIE_CONFIGURATION_UPDATE, this.handleCookies.bind(this));
    }

    handleCookies(cookieUpdateEvent) {
        const updatedCookies = cookieUpdateEvent.detail;

        this._updateConsent(updatedCookies);

        const analyticsEnabled = updatedCookies[this.cookieEnabledName];
        const adsEnabled = updatedCookies[this.cookieAdsEnabledName];

        // Strict undefined check to distinguishe if the cookie has been updated in the event
        if (analyticsEnabled === undefined && adsEnabled === undefined) {
            return;
        }

        // The update only contains changed cookies, so the stored value applies to the others
        const trackingEnabled = (analyticsEnabled ?? CookieStorageHelper.getItem(this.cookieEnabledName))
            || (adsEnabled ?? CookieStorageHelper.getItem(this.cookieAdsEnabledName));

        if (trackingEnabled) {
            this.startGoogleAnalytics();
        } else {
            this.disableEvents();
        }

        if (!trackingEnabled || analyticsEnabled === false) {
            this.removeCookies();
        }
    }

    removeCookies() {
        const allCookies = document.cookie.split(';');
        const gaCookieRegex = /^(_swag_ga|_gat_gtag)/;

        allCookies.forEach(cookie => {
            const cookieName = cookie.split('=')[0].trim();
            if (!cookieName.match(gaCookieRegex)) {
                return;
            }

            CookieStorageHelper.removeItem(cookieName);
        });

        this.storage.removeItem(this._getGclidStorageKey());
        if (window.gtagConfig) {
            delete window.gtagConfig.page_location;
        }
    }

    disableEvents() {
        this.events?.forEach(event => {
            event.disable();
        });
    }

    enableEvents() {
        this.events?.forEach(event => {
            event.enable();
        });
    }

    /**
     * @param {Object} updatedCookies
     * @private
     */
    _updateConsent(updatedCookies) {
        if (Object.keys(updatedCookies).length === 0) {
            return;
        }

        const consentUpdateConfig = {};

        if (Object.hasOwn(updatedCookies, this.cookieEnabledName)) {
            consentUpdateConfig.analytics_storage = updatedCookies[this.cookieEnabledName] ? 'granted' : 'denied';
        }

        if (Object.hasOwn(updatedCookies, this.cookieAdsEnabledName)) {
            consentUpdateConfig.ad_storage = updatedCookies[this.cookieAdsEnabledName] ? 'granted' : 'denied';
            consentUpdateConfig.ad_user_data = updatedCookies[this.cookieAdsEnabledName] ? 'granted' : 'denied';
            consentUpdateConfig.ad_personalization = updatedCookies[this.cookieAdsEnabledName] ? 'granted' : 'denied';
        }

        if (Object.keys(consentUpdateConfig).length === 0) {
            return;
        }

        gtag('consent', 'update', consentUpdateConfig);
    }

    /**
     * @private
     */
    _getGclidStorageKey() {
        return `google-analytics-${window.salesChannelId || ''}-gclid`;
    }
}
