import Plugin from 'src/plugin-system/plugin.class';

/** Space the shown bar takes at the top, so other sticky elements can stick below it. */
const HEIGHT_PROPERTY = '--test-session-bar-height';

/**
 * The bar is part of the cached page and the same for every visitor, so it is rendered hidden.
 * This plugin is only registered in a test session and shows it.
 *
 * @sw-package checkout
 */
export default class TestSessionBarPlugin extends Plugin {
    private el: HTMLElement;

    private resizeObserver?: ResizeObserver;

    public init(): void {
        this.el.classList.remove('d-none');

        // the staging notice sticks to the top as well, above the bar
        const notice = document.querySelector<HTMLElement>('.storefront-staging-info');

        // the heights change when a text wraps or the web fonts load
        this.resizeObserver = new ResizeObserver(() => {
            const top = notice?.offsetHeight ?? 0;

            this.el.style.top = `${top}px`;
            document.documentElement.style.setProperty(HEIGHT_PROPERTY, `${top + this.el.offsetHeight}px`);
        });
        this.resizeObserver.observe(this.el);

        if (notice) {
            this.resizeObserver.observe(notice);
        }
    }

    public destroy(): void {
        this.resizeObserver?.disconnect();
    }
}
