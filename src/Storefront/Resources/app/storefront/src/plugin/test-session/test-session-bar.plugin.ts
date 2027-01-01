import Plugin from 'src/plugin-system/plugin.class';

/** Height of the shown bar, so other sticky elements can stick below it. */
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

        // the height changes when the bar wraps or the web fonts load
        this.resizeObserver = new ResizeObserver(() => {
            document.documentElement.style.setProperty(HEIGHT_PROPERTY, `${this.el.offsetHeight}px`);
        });
        this.resizeObserver.observe(this.el);
    }

    public destroy(): void {
        this.resizeObserver?.disconnect();
    }
}
