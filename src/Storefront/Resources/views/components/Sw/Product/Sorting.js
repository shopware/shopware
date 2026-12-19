export default class FilterSorting extends ShopwareComponent {

    static options = {
        elementId: null,
    };

    init() {
        this.onChange = this.handleChange.bind(this);
        this.el.addEventListener('change', this.onChange);
    }

    handleChange(event) {
        const sorting = event.target.value;

        Shopware.emit('FilterSorting:Change', { elementId: this.options.elementId, sorting });

        this.dispatchEvent('FilterSorting:Change', { sorting });
    }

    destroy() {
        this.el.removeEventListener('change', this.onChange);
    }
}
