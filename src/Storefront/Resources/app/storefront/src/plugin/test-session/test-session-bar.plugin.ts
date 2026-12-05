import Plugin from 'src/plugin-system/plugin.class';
import CookieStorageHelper from 'src/helper/storage/cookie-storage.helper';

/**
 * Name of the cookie that marks a test session, see `CheckoutTestMode::MARKER_COOKIE` in the core.
 */
const MARKER_COOKIE = 'sw-test-session';

/**
 * Custom property with the height of the shown bar. The bar sticks to the top of the window,
 * so other sticky elements, like the cart summary, use it to stick below the bar instead of behind it.
 */
const HEIGHT_PROPERTY = '--test-session-bar-height';

/**
 * Shows the test session bar while the browser carries the marker cookie of a test session.
 * The bar is part of the cached page and the same for every visitor, so it is rendered hidden and only this plugin reveals it.
 * The cookie is a display hint: the storefront session decides whether an order becomes a test order.
 *
 * @sw-package checkout
 */
export default class TestSessionBarPlugin extends Plugin {
    private el: HTMLElement;

    public init(): void {
        // eslint-disable-next-line @typescript-eslint/no-unsafe-call, @typescript-eslint/no-unsafe-member-access
        const marker = CookieStorageHelper.getItem(MARKER_COOKIE) as string | false;

        this.el.hidden = !marker;

        if (!marker) {
            return;
        }

        // the bar wraps on narrow windows and grows once the web fonts are loaded
        new ResizeObserver(() => {
            document.documentElement.style.setProperty(HEIGHT_PROPERTY, `${this.el.offsetHeight}px`);
        }).observe(this.el);
    }
}
