/**
 * Reloads the listing when its filters, sorting, layout or page change.
 *
 * The sorting, the layout switch and the pagination are rendered by the listing and carry its element id,
 * so a listing only reacts to its own controls. Filters are page-wide: the filter panel is a separate element,
 * and every listing of the page shows the same product listing.
 */
export default class ProductListing extends ShopwareComponent {

    static options = {
        contentUrl: null,
        elementId: null,
        pageParamName: 'p',
        sortingParamName: 'order',
    };

    init() {
        this.activeParams = {};

        this.domParser = new DOMParser();
        this.debouncedLoad = this.debounce(this.fetchListing.bind(this), 200);

        this.onFilterChange = this.handleFilterChange.bind(this);
        this.onPageChange = this.handlePageChange.bind(this);
        this.onLayoutChange = this.handleLayoutChange.bind(this);
        this.onSortingChange = this.handleSortingChange.bind(this);
        this.onFilterRemove = this.handleFilterRemove.bind(this);

        this.getStateFromUrl();
        this.registerEvents();
    }

    registerEvents() {
        Shopware.on('Filter:Change', this.onFilterChange);
        Shopware.on('Pagination:Change', this.onPageChange);
        Shopware.on('LayoutSwitch:Change', this.onLayoutChange);
        Shopware.on('FilterSorting:Change', this.onSortingChange);
        Shopware.on('Filter:Remove', this.onFilterRemove);
    }

    /**
     * Without the content system, a listing and its controls both have no element id.
     */
    isOwnControl(elementId) {
        return (elementId ?? null) === (this.options.elementId ?? null);
    }

    handleFilterChange({ paramName, value, activeOptions, removedOptions }) {

        if (activeOptions || removedOptions) {
            const currentOptions = this.activeParams[paramName] ? this.activeParams[paramName].split('|') : [];

            // Multiselect Filter - Remove options.
            if (removedOptions && removedOptions.length > 0) {
                for (const option of removedOptions) {
                    if (currentOptions.includes(option)) {
                        currentOptions.splice(currentOptions.indexOf(option), 1);
                    }
                }
            }

            // Multiselect Filter - Add options.
            if (activeOptions && activeOptions.length > 0) {
                for (const option of activeOptions) {
                    if (!currentOptions.includes(option)) {
                        currentOptions.push(option);
                    }
                }
            }

            value = currentOptions.join('|');
        }

        // Delete the filter parameter if it is empty.
        if (value === null ||
            value === undefined ||
            value === '' ||
            value === false ||
            value.length === 0) {
            delete this.activeParams[paramName];
        } else {
            this.activeParams[paramName] = value;
        }

        // If the filter result changes, reset the page to 1.
        this.activeParams[this.options.pageParamName] = 1;

        this.updateHistory();
        this.loadListing();
    }

    handleFilterRemove({ paramName, option }) {
        let filter = this.activeParams[paramName];

        if (!filter) {
            return;
        }

        if (option) {
            filter = filter.split('|').filter(item => item !== option);
            filter = filter.join('|');

            if (filter.length === 0) {
                delete this.activeParams[paramName];
            } else {
                this.activeParams[paramName] = filter;
            }
        } else {
            delete this.activeParams[paramName];
        }

        this.updateHistory();
        this.loadListing();
    }

    handlePageChange({ elementId, page }) {
        if (!this.isOwnControl(elementId)) {
            return;
        }

        this.activeParams[this.options.pageParamName] = page;
        this.updateHistory();
        this.loadListing();
    }

    handleLayoutChange({ elementId, paramName, layout }) {
        if (!this.isOwnControl(elementId)) {
            return;
        }

        this.activeParams[paramName] = layout;
        this.updateHistory();
        this.loadListing();
    }

    handleSortingChange({ elementId, sorting }) {
        if (!this.isOwnControl(elementId)) {
            return;
        }

        this.activeParams[this.options.sortingParamName] = sorting;
        this.updateHistory();
        this.loadListing();
    }

    getStateFromUrl() {
        const urlParams = new URLSearchParams(window.location.search);
        const params = Object.fromEntries(urlParams.entries());
        this.activeParams = params;
    }

    updateHistory() {
        const url = new URL(window.location);
        const query = new URLSearchParams(this.activeParams).toString();

        history.pushState(null, '', `${url.pathname}?${query}`);
    }

    /**
     * Changes in quick succession, such as several filters, collapse into one `fetchListing()`.
     */
    loadListing() {
        this.debouncedLoad();
    }

    /**
     * Requests the listing right away and replaces it.
     *
     * `Listing:PreLoad` interceptors can add request parameters, finish work through `tasks`,
     * or take over with `cancel`. The parameters they add are not written to the browser history.
     */
    async fetchListing() {
        const elementId = this.options.elementId;
        const requestedState = new URLSearchParams(this.activeParams).toString();
        const data = Shopware.emitCancelableInterception('Listing:PreLoad', {
            elementId,
            params: { ...this.activeParams },
        });

        if (!data) {
            return;
        }

        this.el.classList.add('is--loading');

        try {
            if (data.tasks.length > 0) {
                await Promise.all(data.tasks);
            }

            // contentUrl (Twig path()) already carries the base path and elementId; add the runtime params.
            const url = new URL(this.options.contentUrl, window.location.origin);
            new URLSearchParams(data.params).forEach((value, key) => url.searchParams.set(key, value));

            const response = await fetch(url);
            const html = await response.text();

            // A newer state was requested meanwhile, and its own load replaces the listing.
            if (requestedState !== new URLSearchParams(this.activeParams).toString()) {
                return;
            }

            const fresh = this.domParser
                .parseFromString(html, 'text/html')
                .querySelector(`[data-element-id="${this.el.dataset.elementId}"]`);

            if (!fresh) {
                this.el.classList.remove('is--loading');
                return;
            }

            // Replacing the element re-initializes it; the component system rebinds on the fresh node.
            const layoutSwitchFocused = this.el.contains(document.activeElement)
                && document.activeElement.matches('.sw-product-layout-switch [data-layout]');
            this.el.replaceWith(fresh);
            if (layoutSwitchFocused) {
                fresh.querySelector('.sw-product-layout-switch [data-layout].is--active')?.focus();
            }

            Shopware.emit('Listing:Loaded', { elementId, el: fresh, params: data.params });
        } catch (error) {
            console.error('[Sw:Product:Listing]: Loading the listing failed.', error);

            this.el.classList.remove('is--loading');
        }
    }

    destroy() {
        Shopware.off('Filter:Change', this.onFilterChange);
        Shopware.off('Pagination:Change', this.onPageChange);
        Shopware.off('LayoutSwitch:Change', this.onLayoutChange);
        Shopware.off('FilterSorting:Change', this.onSortingChange);
        Shopware.off('Filter:Remove', this.onFilterRemove);
    }
}
