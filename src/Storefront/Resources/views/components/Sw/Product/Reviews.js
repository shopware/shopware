import ContentElementUtil from 'src/utility/content-element/content-element.util';
import ElementLoadingIndicatorUtil from 'src/utility/loading-indicator/element-loading-indicator.util';

export default class ProductReviews extends ShopwareComponent {
    static options = {
        contentUrl: null,
        productId: null,
        elementId: null,
    };

    init() {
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
        this.debouncedReload();
    }

    handlePageChange({ elementId, page }) {
        if (!ContentElementUtil.isOwnControl(elementId, this.options.elementId)) {
            return;
        }

        this.activeParams.p = page;
        this.debouncedReload();
    }

    handleReviewSubmitted({ productId }) {
        if (!this.isOwnProduct(productId)) {
            return;
        }

        // Reset filters and page, so the new review is not filtered out of view.
        this.activeParams = this.withoutReviewParams();
        this.debouncedReload();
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
     * Turns each review card into a skeleton of the same height. Without cards it shows the loading indicator.
     *
     * @returns {Function} restores the cards, for a failed reload
     */
    startLoading() {
        this.el.setAttribute('aria-busy', 'true');

        const cards = Array.from(this.el.querySelectorAll('.sw-product-reviews__item'));

        if (cards.length === 0) {
            ElementLoadingIndicatorUtil.create(this.el);

            return () => {};
        }

        const originals = cards.map((card) => ({
            card,
            className: card.className,
            content: [...card.childNodes],
        }));

        cards.forEach((card) => {
            const ownClass = card.classList.contains('is--own') ? ' is--own' : '';

            card.style.height = `${card.getBoundingClientRect().height}px`;
            card.className = `sw-product-reviews__item is--loading placeholder-glow${ownClass}`;
            card.setAttribute('aria-hidden', 'true');
            card.innerHTML = this.getSkeletonTemplate();
        });

        return () => originals.forEach(({ card, className, content }) => {
            card.style.height = '';
            card.className = className;
            card.removeAttribute('aria-hidden');
            card.replaceChildren(...content);
        });
    }

    getSkeletonTemplate() {
        return `
            <div class="sw-product-reviews__item-info">
                <span class="placeholder col-3 col-md-2"></span>
                <span class="placeholder col-3 col-md-2"></span>
            </div>
            <div class="sw-product-reviews__item-title"><span class="placeholder col-6 col-md-4"></span></div>
            <div><span class="placeholder col-12 mb-1"></span><span class="placeholder col-8"></span></div>
        `;
    }

    async reload() {
        if (!this.options.contentUrl) {
            return;
        }

        const restore = this.startLoading();

        // contentUrl already has the base path and elementId.
        const url = new URL(this.options.contentUrl, window.location.origin);
        Object.entries(this.activeParams).forEach(([key, value]) => url.searchParams.set(key, value));

        let fresh = null;
        try {
            const response = await fetch(url);
            const html = await response.text();
            fresh = this.domParser
                .parseFromString(html, 'text/html')
                .querySelector(`[data-element-id="${this.el.dataset.elementId}"]`);
        } catch (error) {
            console.error('[Sw:Product:Reviews]: Reload failed.', error);
        }

        this.el.removeAttribute('aria-busy');
        ElementLoadingIndicatorUtil.remove(this.el);

        if (!fresh) {
            restore();

            return;
        }

        // Replace only the children, so this element and its listeners stay.
        this.el.replaceChildren(...fresh.childNodes);

        // Keep the hash: it may name the tab the reviews are in.
        const query = new URLSearchParams(this.activeParams).toString();
        window.history.pushState(null, '', `${window.location.pathname}?${query}${window.location.hash}`);
    }
}
