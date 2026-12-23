import CookieStorage from 'src/helper/storage/cookie-storage.helper';
import { COOKIE_CONFIGURATION_UPDATE } from 'src/plugin/cookie/cookie-configuration.plugin';
import OrderAttributionPlugin from 'src/plugin/order-attribution/order-attribution.plugin';

/**
 * @package checkout
 */
describe('OrderAttributionPlugin tests', () => {
    let referrer = '';

    beforeEach(() => {
        Object.defineProperty(document, 'referrer', { configurable: true, get: () => referrer });
        CookieStorage.setItem('order-attribution-enabled', '1', 30);
    });

    afterEach(() => {
        referrer = '';
        delete document.referrer;
        document.body.className = '';
        window.history.pushState({}, '', '/');
        document.$emitter.reset();
        CookieStorage.removeItem('order-attribution-enabled');
        CookieStorage.removeItem('order-attribution');
    });

    test('stores the campaign and the host of the referrer', () => {
        visit('/?utm_source=google&utm_medium=cpc&p=2&utm_campaign=Fr%C3%BChjahr%3B%2050%25', 'https://www.google.com/search?q=private');

        expect(getAttribution()).toEqual({
            utm_source: 'google',
            utm_medium: 'cpc',
            utm_campaign: 'Frühjahr; 50%',
            referrer: 'www.google.com',
        });
    });

    test('stores an AI assistant that is only visible in the referrer', () => {
        visit('/', 'https://www.perplexity.ai/');

        expect(getAttribution()).toEqual({ referrer: 'www.perplexity.ai' });
    });

    test('stores nothing for a direct visit', () => {
        visit('/?p=2&utm_source=');

        expect(getAttribution()).toBeNull();
    });

    test('keeps the attribution for the browser session only', () => {
        const setCookie = jest.spyOn(document, 'cookie', 'set');

        visit('/?utm_source=google');

        expect(setCookie).toHaveBeenCalledTimes(1);
        expect(setCookie.mock.calls[0][0]).not.toContain('expires');
        setCookie.mockRestore();
    });

    test('stores nothing without consent', () => {
        CookieStorage.removeItem('order-attribution-enabled');

        visit('/?utm_source=google', 'https://www.google.com/');

        expect(getAttribution()).toBeNull();
    });

    test('stores the campaign when consent is given on the landing page', () => {
        CookieStorage.removeItem('order-attribution-enabled');
        visit('/?utm_source=google');

        CookieStorage.setItem('order-attribution-enabled', '1', 30);
        document.$emitter.publish(COOKIE_CONFIGURATION_UPDATE, { 'order-attribution-enabled': true });

        expect(getAttribution()).toEqual({ utm_source: 'google' });
    });

    test('stores nothing for a campaign on an internal link', () => {
        visit('/product', 'http://localhost/?utm_source=homepage-banner');
        visit('/sale?utm_source=homepage-banner', 'http://localhost/');

        expect(getAttribution()).toBeNull();
    });

    test('stores only the known campaign parameters with at most 255 characters', () => {
        visit(`/?utm_source=google&utm_id=1&utm_campaign=${'a'.repeat(254)}🌷🌷`);

        expect(getAttribution()).toEqual({ utm_source: 'google', utm_campaign: `${'a'.repeat(254)}🌷` });
    });

    test('removes the attribution when consent is withdrawn', () => {
        visit('/?utm_source=google');

        CookieStorage.removeItem('order-attribution-enabled');
        document.$emitter.publish(COOKIE_CONFIGURATION_UPDATE, { 'order-attribution-enabled': false });

        expect(getAttribution()).toBeNull();
    });

    test('removes the attribution on the next page when another consent manager withdrew consent', () => {
        visit('/?utm_source=google');
        CookieStorage.removeItem('order-attribution-enabled');

        visit('/product', 'http://localhost/');

        expect(getAttribution()).toBeNull();
    });

    test('replaces the attribution with a newer campaign', () => {
        visit('/?utm_source=google&utm_term=shoes');
        visit('/?utm_source=newsletter');

        expect(getAttribution()).toEqual({ utm_source: 'newsletter' });
    });

    test('replaces the attribution with a newer referring website', () => {
        visit('/?utm_source=google');
        visit('/', 'https://www.perplexity.ai/');

        expect(getAttribution()).toEqual({ referrer: 'www.perplexity.ai' });
    });

    test('keeps the attribution when the visitor returns directly', () => {
        visit('/?utm_source=google');
        visit('/');

        expect(getAttribution()).toEqual({ utm_source: 'google' });
    });

    test('stores nothing when consent is declined', () => {
        CookieStorage.setItem('order-attribution-enabled', '0', 30);

        visit('/?utm_source=google', 'https://www.google.com/');

        expect(getAttribution()).toBeNull();
    });

    test('keeps a newer campaign of another tab when unrelated cookie preferences change', () => {
        visit('/?utm_source=google');
        CookieStorage.setItem('order-attribution', encodeURIComponent(JSON.stringify({ utm_source: 'newsletter' })));

        document.$emitter.publish(COOKIE_CONFIGURATION_UPDATE, { 'youtube-video': true });

        expect(getAttribution()).toEqual({ utm_source: 'newsletter' });
    });

    test('keeps a newer campaign of another tab when the plugins are initialized again', () => {
        const plugin = visit('/?utm_source=google');
        CookieStorage.setItem('order-attribution', encodeURIComponent(JSON.stringify({ utm_source: 'newsletter' })));

        plugin._update();

        expect(getAttribution()).toEqual({ utm_source: 'newsletter' });
    });

    test('keeps the attribution when the campaign parameters are blank', () => {
        visit('/?utm_source=google');
        visit('/?utm_source=%20');

        expect(getAttribution()).toEqual({ utm_source: 'google' });
    });

    test('ignores campaign parameters on internal links', () => {
        visit('/?utm_source=google');
        visit('/sale?utm_source=homepage-banner', 'http://localhost/');

        expect(getAttribution()).toEqual({ utm_source: 'google' });
    });

    test.each([
        'frontend-checkout-finish-page',
        'frontend-account-edit-order-page',
    ])('ignores the payment provider as referrer on %s', (route) => {
        visit('/?utm_source=google');
        document.body.className = `is-act-index is-active-route-${route}`;

        visit('/', 'https://www.paypal.com/');

        expect(getAttribution()).toEqual({ utm_source: 'google' });
    });

    function visit(url, from = '') {
        window.history.pushState({}, '', url);
        referrer = from;

        return new OrderAttributionPlugin(document);
    }

    function getAttribution() {
        const cookie = CookieStorage.getItem('order-attribution');

        return cookie ? JSON.parse(decodeURIComponent(cookie)) : null;
    }
});
