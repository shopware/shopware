import CookieStorage from 'src/helper/storage/cookie-storage.helper';
import { COOKIE_CONFIGURATION_UPDATE } from 'src/plugin/cookie/cookie-configuration.plugin';
import Plugin from 'src/plugin-system/plugin.class';

const CAMPAIGN_PARAMETERS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];
const MAX_LENGTH = 255;

/**
 * Remembers the campaign parameters and the referrer of a visit for the order, once the visitor has given consent.
 * It runs in the browser because landing pages come from the HTTP cache.
 *
 * @sw-package checkout
 */
export default class OrderAttributionPlugin extends Plugin {

    static options = {
        consentCookie: 'order-attribution-enabled',
        attributionCookie: 'order-attribution',
        // Payment providers send the customer back to these pages
        ignoreReferrerSelector: '[class*="is-active-route-frontend-checkout-"], [class*="is-active-route-frontend-account-"]',
    };

    init() {
        this.updateAttribution();

        document.$emitter.subscribe(COOKIE_CONFIGURATION_UPDATE, ({ detail }) => {
            if (Object.hasOwn(detail, this.options.consentCookie)) {
                this.updateAttribution();
            }
        });
    }

    updateAttribution() {
        const { consentCookie, attributionCookie } = this.options;

        if (CookieStorage.getItem(consentCookie) !== '1') {
            CookieStorage.removeItem(attributionCookie);
            return;
        }

        const attribution = this.getAttribution();

        if (attribution) {
            CookieStorage.setItem(attributionCookie, encodeURIComponent(JSON.stringify(attribution)));
        }
    }

    /**
     * The latest campaign or referring website wins, a direct visit keeps what is stored
     *
     * @returns {Object<string, string>|null}
     */
    getAttribution() {
        const referrer = document.referrer ? new URL(document.referrer).hostname : null;
        if (referrer === window.location.hostname) {
            return null;
        }

        const attribution = this.getCampaign();
        if (referrer && !document.body.matches(this.options.ignoreReferrerSelector)) {
            attribution.referrer = referrer;
        }

        return Object.keys(attribution).length ? attribution : null;
    }

    /**
     * @returns {Object<string, string>}
     */
    getCampaign() {
        const search = new URLSearchParams(window.location.search);
        const campaign = {};

        CAMPAIGN_PARAMETERS.forEach((name) => {
            const value = search.get(name)?.trim();

            if (value) {
                campaign[name] = Array.from(value).slice(0, MAX_LENGTH).join('');
            }
        });

        return campaign;
    }
}
