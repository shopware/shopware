import PageLoadingIndicatorUtil from 'src/utility/loading-indicator/page-loading-indicator.util';

/**
 * Switches to the variant matching the selected options.
 *
 * `VariantSelection:PreChange` runs once the variant is known and before the page navigates to it.
 * Interceptors can change the `url`, finish work through `tasks`, or take over with `cancel`.
 * `VariantSelection:Change` reports the switch right before navigating.
 */
export default class VariantSelection extends ShopwareComponent {
    static options = {
        focusHandlerKey: 'product-variant-selection',
        productId: null,
        url: null,
    };

    init() {
        if (this.el.nodeName.toLowerCase() !== 'form') {
            console.error(
                new Error('This component can only be applied to a form element!'),
            );

            return;
        }

        this.onChange = this.handleChange.bind(this);
        this.el.addEventListener('change', this.onChange);

        if (window.focusHandler) {
            window.focusHandler.resumeFocusStatePersistent(
                this.options.focusHandlerKey,
            );
        }
    }

    destroy() {
        this.el.removeEventListener('change', this.onChange);
    }

    serialize() {
        const values = {};
        this.el.querySelectorAll('input, select').forEach((field) => {
            if (!field.name || field.disabled) {
                return;
            }
            if (field.type === 'radio' && !field.checked) {
                return;
            }
            values[field.name] = field.value;
        });
        return values;
    }

    async handleChange(event) {
        if (!this.options.url) {
            return;
        }

        if (window.focusHandler) {
            window.focusHandler.saveFocusStatePersistent(
                this.options.focusHandlerKey,
                `[id="${event.target.id}"]`,
            );
        }

        const switched = event.target.name;
        const options = this.serialize();
        const query = new URLSearchParams({
            switched,
            options: JSON.stringify(options),
        });

        PageLoadingIndicatorUtil.create();

        try {
            const response = await window.fetch(`${this.options.url}?${query.toString()}`, {
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
            const { url } = await response.json();
            const productId = this.options.productId;

            const data = Shopware.emitInterception('VariantSelection:PreChange', {
                productId,
                switched,
                options,
                url,
                cancel: false,
                tasks: [],
            });

            if (data.cancel) {
                PageLoadingIndicatorUtil.remove();
                return;
            }

            if (data.tasks.length > 0) {
                await Promise.all(data.tasks);
            }

            Shopware.emit('VariantSelection:Change', { productId, switched, options, url: data.url });

            this.redirectToVariant(data.url);
        } catch (error) {
            console.error('[Sw:Product:VariantSelection]: Switching the variant failed.', error);

            PageLoadingIndicatorUtil.remove();
        }
    }

    redirectToVariant(url) {
        window.location.replace(url);
    }
}
