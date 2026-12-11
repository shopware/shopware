/*
 * @sw-package inventory
 */

import Plugin from 'src/plugin-system/plugin.class';

/**
 * shows the URL of the variant that the URL of its main product displays
 */
export default class DisplayedVariantUrlPlugin extends Plugin {

    static options = {
        url: '',
    };

    init() {
        if (!this.options.url) {
            return;
        }

        const url = new URL(this.options.url, window.location.origin);

        if (url.origin !== window.location.origin || url.search !== '') {
            return;
        }

        url.search = window.location.search;
        url.hash = window.location.hash;

        window.history.replaceState(window.history.state, '', url.toString());
    }
}
