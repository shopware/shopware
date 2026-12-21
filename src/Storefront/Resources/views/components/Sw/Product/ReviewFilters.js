export default class ProductReviewFilters extends ShopwareComponent {

    static options = {
        productId: null,
    };

    init() {
        this.onChange = this.onChange.bind(this);
        this.controls = this.el.querySelectorAll('.js-reviews-sort, .js-reviews-language-toggle, .js-reviews-points');
        this.controls.forEach((el) => el.addEventListener('change', this.onChange));

        // A submitted review resets the list to the unfiltered default, so keep these controls in sync.
        this.onReviewSubmitted = this.handleReviewSubmitted.bind(this);
        window.Shopware.on('ReviewForm:Submitted', this.onReviewSubmitted);

        // The filter item with the badge sits inside this element, so it is initialised after it.
        // The filters that are active from the start are reported once it listens.
        window.queueMicrotask(() => this.updateBadge());
    }

    destroy() {
        this.controls.forEach((el) => el.removeEventListener('change', this.onChange));
        window.Shopware.off('ReviewForm:Submitted', this.onReviewSubmitted);
    }

    handleReviewSubmitted({ productId }) {
        if (productId && productId === this.options.productId) {
            this.reset();
        }
    }

    reset() {
        const sort = this.el.querySelector('.js-reviews-sort');
        if (sort) {
            sort.value = 'createdAt';
        }

        this.el.querySelectorAll('.js-reviews-language-toggle, .js-reviews-points').forEach((filter) => {
            filter.checked = false;
        });

        this.updateBadge();
    }

    onChange() {
        const params = {};

        const sort = this.el.querySelector('.js-reviews-sort');
        if (sort && sort.value) {
            params.sort = sort.value;
        }

        const language = this.el.querySelector('.js-reviews-language-toggle');
        if (language && language.checked) {
            params.language = language.value;
        }

        // Several star ratings are one value, separated like the options of a listing filter.
        const points = Array.from(this.el.querySelectorAll('.js-reviews-points:checked'), (el) => el.value);
        if (points.length > 0) {
            params.points = points.join('|');
        }

        this.updateBadge();

        // The Sw:Product:Reviews element on the page listens and reloads its list; the filters render none.
        window.Shopware.emit('ReviewFilters:Change', { productId: this.options.productId, params });
    }

    /** Tells the filter item how many filters are active. It listens on the element around the filters. */
    updateBadge() {
        const filter = this.el.querySelector('.sw-filter');
        if (!filter) {
            return;
        }

        const count = this.el.querySelectorAll('.js-reviews-language-toggle:checked, .js-reviews-points:checked').length;

        filter.dispatchEvent(new CustomEvent('Filter:UpdateBadge', {
            detail: { content: count > 0 ? `${count}` : '' },
        }));
    }
}
