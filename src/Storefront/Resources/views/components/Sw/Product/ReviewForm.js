export default class ProductReviewForm extends ShopwareComponent {

    static options = {
        productId: null,
        editLabel: null,
    };

    init() {
        this.modalEl = this.el.querySelector('.sw-product-review-form__modal');

        // Guests get the login modal instead of the form.
        this.loginLink = this.el.querySelector('.sw-product-review-form__login-link');
        this.formEl = this.el.querySelector('.sw-product-review-form__form');
        if (!this.formEl) {
            this.onLoginModalShow = this.onLoginModalShow.bind(this);
            this.modalEl?.addEventListener('show.bs.modal', this.onLoginModalShow);

            return;
        }

        this.triggerBtn = this.el.querySelector('.sw-product-review-form__trigger');
        this.emptyText = this.el.querySelector('.sw-product-review-form__empty');
        this.errorAlert = this.el.querySelector('.sw-product-review-form__error');
        this.idInput = this.formEl.querySelector('input[name="id"]');

        // Sw:Form submits the form and reports the result over the event bus.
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
    }

    /** 
     * Passes the current hash to the login, so the guest returns to the same tab. 
     */
    onLoginModalShow() {
        const fragment = window.location.hash.slice(1);
        if (!this.loginLink || !fragment) {
            return;
        }

        const url = new URL(this.loginLink.href);
        if (!url.searchParams.has('redirectTo')) {
            return;
        }

        url.searchParams.set('redirectParameters[_fragment]', fragment);
        this.loginLink.href = url.toString();
    }

    isOwnForm(payload) {
        return Boolean(payload) && payload.form === this.formEl;
    }

    onModalShow() {
        this.toggle(this.errorAlert, false);
    }

    onFormResponse(payload) {
        if (!this.isOwnForm(payload)) {
            return;
        }

        // Keep the review id, so the next submit edits this review instead of creating a new one.
        const reviewId = payload.payload?.id;
        if (reviewId && this.idInput) {
            this.idInput.value = reviewId;
        }

        this.toggle(this.emptyText, false);
        this.setEditLabel();

        // The review list confirms the review and takes the focus, so the modal has to give it back first.
        this.closeModal(() => {
            window.Shopware.emit('ReviewForm:Submitted', { productId: this.options.productId, form: this.formEl });
        });
    }

    closeModal(onClosed) {
        const modal = window.bootstrap?.Modal.getInstance(this.modalEl);
        if (modal) {
            this.modalEl.addEventListener('hidden.bs.modal', onClosed, { once: true });
            modal.hide();
        } else {
            onClosed();
        }
    }

    onFormError(payload) {
        if (!this.isOwnForm(payload)) {
            return;
        }

        this.toggle(this.errorAlert, true);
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
