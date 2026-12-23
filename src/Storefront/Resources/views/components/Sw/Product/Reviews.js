import ContentElementUtil from 'src/utility/content-element/content-element.util';

export default class ProductReviews extends ShopwareComponent {
    static options = {
        contentUrl: null,
        productId: null,
        elementId: null,
    };

    init() {
        this.contentEl = this.el.querySelector('.sw-product-reviews__content');
        this.statusEl = this.el.querySelector('.sw-product-reviews__status');
        this.confirmationEl = this.el.querySelector('.sw-product-reviews__confirmation');
        this.errorEl = this.el.querySelector('.sw-product-reviews__error');
        this.domParser = new DOMParser();
        this.activeParams = this.paramsFromUrl();
        this.debouncedReload = this.debounce(this.reload.bind(this), 200);

        this.onFiltersChange = this.handleFiltersChange.bind(this);
        this.onPageChange = this.handlePageChange.bind(this);
        this.onReviewSubmitted = this.handleReviewSubmitted.bind(this);

        window.Shopware.on('ReviewFilters:Change', this.onFiltersChange);
        window.Shopware.on('Pagination:Change', this.onPageChange);
        window.Shopware.on('ReviewForm:Submitted', this.onReviewSubmitted);
    }

    destroy() {
        window.Shopware.off('ReviewFilters:Change', this.onFiltersChange);
        window.Shopware.off('Pagination:Change', this.onPageChange);
        window.Shopware.off('ReviewForm:Submitted', this.onReviewSubmitted);
    }

    isOwnProduct(productId) {
        return Boolean(productId) && productId === this.options.productId;
    }

    handleFiltersChange({ productId, params }) {
        if (!this.isOwnProduct(productId)) {
            return;
        }

        // Also drops the page, so the list starts at page one.
        this.activeParams = { ...this.withoutReviewParams(), ...params };
        this.toggleConfirmation(false);
        this.debouncedReload('announce');
    }

    handlePageChange({ elementId, page }) {
        if (!ContentElementUtil.isOwnControl(elementId, this.options.elementId)) {
            return;
        }

        this.activeParams.p = page;
        this.toggleConfirmation(false);
        this.debouncedReload('focus');
    }

    handleReviewSubmitted({ productId }) {
        if (!this.isOwnProduct(productId)) {
            return;
        }

        // Reset filters and page, so the new review is not filtered out of view.
        this.activeParams = this.withoutReviewParams();
        this.toggleConfirmation(true);
        this.confirmationEl?.focus();
        this.debouncedReload();
    }

    toggleConfirmation(visible) {
        this.toggleAlert(this.confirmationEl, visible);
    }

    toggleAlert(alertEl, visible) {
        if (!alertEl) {
            return;
        }

        alertEl.hidden = !visible;
        alertEl.classList.toggle('d-none', !visible);
    }

    withoutReviewParams() {
        const preserved = { ...this.activeParams };
        ['sort', 'language', 'points', 'p'].forEach((key) => delete preserved[key]);

        return preserved;
    }

    paramsFromUrl() {
        const params = {};
        new URLSearchParams(window.location.search).forEach((value, key) => {
            params[key] = value;
        });

        return params;
    }

    /**
     * The templates render a hidden Sw:Product:ReviewItemPlaceholder for each review item, and one for an empty list.
     * Their styles show it while this element is loading.
     */
    setLoading(loading) {
        this.el.classList.toggle('is--loading', loading);

        if (loading) {
            this.el.setAttribute('aria-busy', 'true');
        } else {
            this.el.removeAttribute('aria-busy');
        }
    }

    /**
     * @param {'announce'|'focus'} [after] Announce the new result, or move focus to it.
     */
    async reload(after) {
        if (!this.options.contentUrl) {
            return;
        }

        this.setLoading(true);
        this.statusEl.textContent = '';
        this.toggleAlert(this.errorEl, false);

        // contentUrl already has the base path and elementId.
        const url = new URL(this.options.contentUrl, window.location.origin);
        Object.entries(this.activeParams).forEach(([key, value]) => url.searchParams.set(key, value));

        let fresh = null;
        try {
            const response = await fetch(url);
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const html = await response.text();
            fresh = this.domParser
                .parseFromString(html, 'text/html')
                .querySelector(`[data-element-id="${this.el.dataset.elementId}"]`);
        } catch (error) {
            console.error('[Sw:Product:Reviews]: Reload failed.', error);
        }

        this.setLoading(false);

        // The old list stays, but the filters already show the new selection: tell the customer it did not apply.
        if (!fresh) {
            this.toggleAlert(this.errorEl, true);
            return;
        }

        this.contentEl.replaceChildren(...fresh.querySelector('.sw-product-reviews__content').childNodes);

        if (after === 'announce') {
            this.statusEl.textContent = fresh.querySelector('.sw-product-reviews__status').dataset.message;
        }

        if (after === 'focus') {
            this.focusFirstReview();
        }

        // Keep the hash: it may name the tab the reviews are in.
        const query = new URLSearchParams(this.activeParams).toString();
        window.history.pushState(null, '', `${window.location.pathname}?${query}${window.location.hash}`);
    }

    focusFirstReview() {
        const first = this.contentEl.querySelector('.sw-product-review-item');
        first?.setAttribute('tabindex', '-1');
        first?.focus({ preventScroll: true });
        this.el.scrollIntoView({ block: 'start' });
    }
}
