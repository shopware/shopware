export default class ProductReviewForm extends ShopwareComponent {

    static options = {
        productId: null,
        editLabel: null,
        reviewsSelector: '[data-component="Sw:Product:Reviews"]',
    };

    init() {
        this.modalEl = this.el.querySelector('.sw-product-review-form__modal');

        // Guests only get the login notice, which Bootstrap opens on its own.
        this.loginLink = this.el.querySelector('.sw-product-review-form__login-link');
        this.formEl = this.el.querySelector('.sw-product-review-form__form');
        if (!this.formEl) {
            this.onLoginModalShow = this.onLoginModalShow.bind(this);
            this.modalEl?.addEventListener('show.bs.modal', this.onLoginModalShow);

            return;
        }

        this.triggerBtn = this.el.querySelector('.sw-product-review-form__trigger');
        this.emptyText = this.el.querySelector('.sw-product-review-form__empty');
        this.successAlert = this.el.querySelector('.sw-product-review-form__success');
        this.errorAlert = this.el.querySelector('.sw-product-review-form__error');
        this.idInput = this.formEl.querySelector('input[name="id"]');

        // Sw:Form owns the AJAX submit and emits the outcome on the bus; we only react to our own form.
        this.onFormResponse = this.onFormResponse.bind(this);
        this.onFormError = this.onFormError.bind(this);
        this.onModalShow = this.onModalShow.bind(this);
        window.Shopware.on('Form:Response', this.onFormResponse);
        window.Shopware.on('Form:Error', this.onFormError);
        this.modalEl?.addEventListener('show.bs.modal', this.onModalShow);
    }

    destroy() {
        if (!this.formEl) {
            this.modalEl?.removeEventListener('show.bs.modal', this.onLoginModalShow);

            return;
        }

        window.Shopware.off('Form:Response', this.onFormResponse);
        window.Shopware.off('Form:Error', this.onFormError);
        this.modalEl?.removeEventListener('show.bs.modal', this.onModalShow);

        // The confirmation may have moved out of this element.
        if (this.successAlert && !this.el.contains(this.successAlert)) {
            this.successAlert.remove();
        }
    }

    /**
     * The login returns to the product page. Handing it the current hash brings a guest back to the
     * place they left, such as an opened tab, without this element having to know what the hash means.
     */
    onLoginModalShow() {
        const fragment = window.location.hash.slice(1);
        if (!this.loginLink || !fragment) {
            return;
        }

        const url = new URL(this.loginLink.href);
        url.searchParams.set('redirectParameters[_fragment]', fragment);
        this.loginLink.href = url.toString();
    }

    isOwnForm(payload) {
        return Boolean(payload) && payload.form === this.formEl;
    }

    /** Reopening to edit clears the previous round's confirmation and error. */
    onModalShow() {
        this.toggle(this.successAlert, false);
        this.toggle(this.errorAlert, false);
    }

    /**
     * A saved review is held for moderation, but the list shows a customer their own pending review, so
     * the Product Reviews element reloads to reveal it. Here the modal closes and gives way to the
     * confirmation, and the trigger now offers to edit the review.
     */
    onFormResponse(payload) {
        if (!this.isOwnForm(payload)) {
            return;
        }

        // Adopt the created/updated review id (from the JSON response) so a follow-up edit targets it
        // instead of creating a duplicate.
        const reviewId = payload.payload?.id;
        if (reviewId && this.idInput) {
            this.idInput.value = reviewId;
        }

        if (this.modalEl) {
            window.bootstrap?.Modal.getInstance(this.modalEl)?.hide();
        }

        // The invitation to write the first review is answered.
        this.toggle(this.emptyText, false);
        this.setEditLabel();
        this.placeSuccessAlert();
        this.toggle(this.successAlert, true);
        this.successAlert?.focus();

        window.Shopware.emit('ReviewForm:Submitted', { productId: this.options.productId, form: this.formEl });
    }

    onFormError(payload) {
        if (!this.isOwnForm(payload)) {
            return;
        }

        this.toggle(this.errorAlert, true);
    }

    /**
     * The confirmation reads best right above the list it is about. The list is a separate element that
     * may not be placed, so the confirmation moves there only when a list of the same product exists and
     * otherwise stays below the trigger. It goes before the list, because the list swaps its own content
     * when it reloads.
     */
    placeSuccessAlert() {
        const reviews = Array.from(document.querySelectorAll(this.options.reviewsSelector))
            .find((el) => this.readProductId(el) === this.options.productId);

        if (!reviews || !this.successAlert) {
            return;
        }

        reviews.before(this.successAlert);
        this.successAlert.classList.add('is--above-reviews');
    }

    readProductId(el) {
        try {
            return JSON.parse(el.dataset.componentOptions ?? '{}').productId ?? null;
        } catch {
            return null;
        }
    }

    setEditLabel() {

        if (!this.options.editLabel) {
            return;
        }

        const modalTitle = this.modalEl?.querySelector('.sw-modal__title');

        [this.triggerBtn, modalTitle].forEach((el) => {
            if (el) {
                el.textContent = this.options.editLabel;
            }
        });
    }

    toggle(el, visible) {
        if (!el) {
            return;
        }

        el.hidden = !visible;
        el.classList.toggle('d-none', !visible);
    }
}
