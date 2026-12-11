export default class BuyButton extends ShopwareComponent {

    static options = {
        redirectSelector: '[name="redirectTo"]',
        redirectParamSelector: '[data-redirect-parameters="true"]',
        quantityFallbackSelector: '[data-quantity-fallback="true"]',
        redirectTo: 'frontend.cart.offcanvas',
        productId: null,
    };

    init() {
        this.redirectInput = this.el.querySelector(this.options.redirectSelector);
        this.redirectParamInput = this.el.querySelector(this.options.redirectParamSelector);
        this.quantityFallback = this.el.querySelector(this.options.quantityFallbackSelector);

        if (this.redirectInput) {
            this.redirectInput.value = this.options.redirectTo;
        }

        if (this.redirectParamInput) {
            this.redirectParamInput.disabled = true;
        }

        if (this.quantityFallback) {
            // A quantity selector linked through the `form` attribute supplies the quantity, so the fallback must not override it.
            this.quantityFallback.disabled = Array.from(this.el.elements)
                .some((field) => field !== this.quantityFallback && field.name === this.quantityFallback.name);
        }

        this.disabled = false;
        this.isSubmitting = false;

        this.onFormSubmit = this.onFormSubmit.bind(this);
        this.el.addEventListener('submit', this.onFormSubmit);

        this.onDisable = this.handleDisabledChange.bind(this, true);
        this.onEnable = this.handleDisabledChange.bind(this, false);
        Shopware.on('BuyButton:Disable', this.onDisable);
        Shopware.on('BuyButton:Enable', this.onEnable);
    }

    async onFormSubmit(event) {
        event.preventDefault();

        if (this.disabled || this.isSubmitting) {
            return;
        }

        this.isSubmitting = true;
        let data = null;

        try {
            data = await Shopware.awaitCancelableInterception('BuyButton:PreSubmit', {
                productId: this.options.productId,
                form: this.el,
                requestUrl: this.el.getAttribute('action'),
                formData: Shopware.serializeForm(this.el),
            });
        } catch (error) {
            console.error('[Sw:Product:BuyButton]: A pre-submit task failed, the product was not added.', error);
        } finally {
            this.isSubmitting = false;
        }

        if (data) {
            this.submit(data);
        }
    }

    /**
     * Reads the request from the payload, because tasks may still have changed it.
     */
    submit({ productId, form, requestUrl, formData }) {
        Shopware.emit('BuyButton:Submit', { productId, form, requestUrl, formData });

        window.PluginManager.callPluginMethod('OffCanvasCart', 'openOffCanvas', requestUrl, formData);
    }

    /**
     * Hides the buy action of a product and ignores its submits while it is disabled, for example while another element offers a different one.
     */
    handleDisabledChange(disabled, { productId } = {}) {
        if (productId && productId === this.options.productId) {
            this.setDisabled(disabled);
        }
    }

    setDisabled(disabled) {
        this.disabled = disabled;
        this.el.classList.toggle('d-none', disabled);
    }

    destroy() {
        this.el.removeEventListener('submit', this.onFormSubmit);
        Shopware.off('BuyButton:Disable', this.onDisable);
        Shopware.off('BuyButton:Enable', this.onEnable);
    }
}
