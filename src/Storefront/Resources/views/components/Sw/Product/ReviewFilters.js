export default class ProductReviewFilters extends ShopwareComponent {

    static options = {
        productId: null,
    };

    init() {
        this.onChange = this.onChange.bind(this);
        this.controls = this.el.querySelectorAll('.js-reviews-sort, .js-reviews-language-toggle, .js-reviews-points');
        this.controls.forEach((el) => el.addEventListener('change', this.onChange));

        // The list drops its filters after a submitted review, so reset the controls too.
        this.onReviewSubmitted = this.handleReviewSubmitted.bind(this);
        window.Shopware.on('ReviewForm:Submitted', this.onReviewSubmitted);

        // Sw:Filter:Item sits inside this element and initialises later. Wait for it before the first badge update.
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

        // Several ratings are sent as one value: "5|2".
        const points = Array.from(this.el.querySelectorAll('.js-reviews-points:checked'), (el) => el.value);
        if (points.length > 0) {
            params.points = points.join('|');
        }

        this.updateBadge();

        // Sw:Product:Reviews listens and reloads its list.
        window.Shopware.emit('ReviewFilters:Change', { productId: this.options.productId, params });
    }

    /** Tells Sw:Filter:Item how many filters are active. */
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
