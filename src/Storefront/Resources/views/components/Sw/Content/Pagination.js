/**
 * Reports the selected page with `Pagination:Change`.
 *
 * The events carry the id of the element that renders the pagination, for example a product listing
 * or the reviews of a product, so each of them reacts only to its own pagination.
 */
export default class Pagination extends ShopwareComponent {

    static options = {
        useHref: false,
        elementId: null,
        scope: null,
    };

    init() {
        this.onClick = this.handleClick.bind(this);
        this.el.addEventListener('click', this.onClick);
    }

    handleClick(event) {
        const item = event.target.closest('a[data-page]');

        if (!item || !this.el.contains(item)) {
            return;
        }

        if (!this.options.useHref) {
            event.preventDefault();
        }

        const { elementId, scope } = this.options;
        let page = parseInt(item.getAttribute('data-page') ?? 1, 10);

        ({ page } = Shopware.emitInterception('Pagination:PreChange', { elementId, scope, page }));

        Shopware.emit('Pagination:Change', { elementId, scope, page });

        this.setActiveItem(page);
    }

    setActiveItem(page) {
        this.el.querySelectorAll('a[data-page]').forEach(item => {
            item.parentElement.classList.remove('active');
        });

        this.el.querySelector(`.page-${page}`)?.classList.add('active');
    }

    destroy() {
        this.el.removeEventListener('click', this.onClick);
    }
}
