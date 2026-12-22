import Plugin from 'src/plugin-system/plugin.class';
import CookieStorageHelper from 'src/helper/storage/cookie-storage.helper';

/** Same cookie as `CheckoutTestMode::MARKER_COOKIE` in the core. */
const MARKER_COOKIE = 'sw-test-session';

/** Height of the shown bar, so other sticky elements can stick below it. */
const HEIGHT_PROPERTY = '--test-session-bar-height';

/**
 * The bar is part of the cached page and the same for every visitor, so it is rendered hidden and only this plugin shows it.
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

        // the height changes when the bar wraps or the web fonts load
        new ResizeObserver(() => {
            document.documentElement.style.setProperty(HEIGHT_PROPERTY, `${this.el.offsetHeight}px`);
        }).observe(this.el);
    }
}
