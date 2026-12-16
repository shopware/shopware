/**
 * Deep links for the tabs of a panel: the open tab is kept in the URL hash, and a hash that names one
 * of the tabs opens it. Bootstrap 5 has no option for this.
 *
 * The hash names a tab and not a panel. With several panels on a page each one looks for the hash
 * among its own tabs and ignores it otherwise.
 */
export default class TabsPanel extends ShopwareComponent {

    static options = {
        deepLinking: true,
        panelSelector: '[data-component="Sw:Tabs:Panel"]',
        hashAttribute: 'data-tab-hash',
    };

    init() {
        if (!this.options.deepLinking) {
            return;
        }

        this.onTabShown = this.onTabShown.bind(this);
        this.openTabFromHash = this.openTabFromHash.bind(this);
        this.el.addEventListener('shown.bs.tab', this.onTabShown);
        window.addEventListener('hashchange', this.openTabFromHash);

        this.openTabFromHash();
    }

    destroy() {
        this.el.removeEventListener('shown.bs.tab', this.onTabShown);
        window.removeEventListener('hashchange', this.openTabFromHash);
    }

    /** A panel inside one of the tabs handles its own tabs. */
    isOwn(el) {
        return el.closest(this.options.panelSelector) === this.el;
    }

    onTabShown(event) {
        const trigger = event.target;
        if (!this.isOwn(trigger)) {
            return;
        }

        const target = trigger.getAttribute('data-bs-target');
        const hash = target ? this.el.querySelector(target)?.getAttribute(this.options.hashAttribute) : null;
        if (!hash || window.location.hash === `#${hash}`) {
            return;
        }

        // Replacing the entry keeps the history free of one step per tab, and it does not scroll.
        window.history.replaceState(window.history.state, '', `#${hash}`);
    }

    openTabFromHash() {
        const hash = window.location.hash.slice(1);
        if (!hash) {
            return;
        }

        // Compared as a value, so the hash never ends up inside a selector.
        const pane = Array.from(this.el.querySelectorAll(`[${this.options.hashAttribute}]`))
            .find((el) => this.isOwn(el) && el.getAttribute(this.options.hashAttribute) === hash);
        const trigger = pane?.id ? this.el.querySelector(`[data-bs-target="#${pane.id}"]`) : null;
        if (!trigger) {
            return;
        }

        window.bootstrap.Tab.getOrCreateInstance(trigger).show();

        // The hash is not the id of an element, so the browser does not scroll to the tabs on its own.
        this.el.scrollIntoView({ block: 'start' });
    }
}
