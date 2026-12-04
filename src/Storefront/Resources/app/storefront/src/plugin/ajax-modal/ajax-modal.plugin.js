/** @deprecated tag:v6.8.0 - HttpClient is deprecated. Use native fetch API instead. */
import HttpClient from 'src/service/http-client.service';
import Plugin from 'src/plugin-system/plugin.class';
import LoadingIndicatorUtil from 'src/utility/loading-indicator/loading-indicator.util';
import PseudoModalUtil from 'src/utility/modal-extension/pseudo-modal.util';

const PSEUDO_MODAL_TEMPLATE_CONTENT_CLASS = 'js-pseudo-modal-template-content-element';

/**
 * This class extends the Bootstrap modal functionality by
 * adding an event listener to modal triggers that contain
 * a special "data-url" attribute which is needed to load
 * the modal content by AJAX
 *
 * Notice: The response template needs to have the markup as defined in the Bootstrap docs
 * https://getbootstrap.com/docs/5.2/components/modal/#live-demo
 *
 * @sw-package framework
 */
export default class AjaxModalPlugin extends Plugin {

    static options = {
        modalBackdrop: true,

        urlAttribute: 'data-url',

        prevUrlAttribute: 'data-prev-url',

        modalClassAttribute: 'data-modal-class',

        modalClass: null,

        centerLoadingIndicatorClass: 'text-center',
    };

    /** @deprecated tag:v6.8.0 - HttpClient is deprecated. Use native fetch API instead. */
    httpClient = !window.Feature.isActive('v6.8.0.0') ? new HttpClient() : undefined;

    init() {
        this._registerEvents();
    }

    /**
     * Register events
     * @private
     */
    _registerEvents() {
        if (!this._boundOnClickHandleAjaxModal) {
            this._boundOnClickHandleAjaxModal = this._onClickHandleAjaxModal.bind(this);
        }

        this.el.removeEventListener('click', this._boundOnClickHandleAjaxModal);
        this.el.addEventListener('click', this._boundOnClickHandleAjaxModal);
    }

    /**
     * When clicking/touching the modal trigger the button shall
     * show a loading indicator and an AJAX request needs to be triggered.
     * The response then has to be placed inside the modal which will show up.
     * @param {Event} event
     * @private
     */
    _onClickHandleAjaxModal(event) {
        if (event.cancelable) {
            event.preventDefault();
            event.stopPropagation();
        }

        /**
         * The trigger keeps the focus until the modal is fully shown.
         * Bootstrap can not hide a modal during its transition, so another modal would leave its backdrop behind.
         */
        if (this._isModalOpening) {
            return;
        }

        this._isModalOpening = true;

        const pseudoModal = new PseudoModalUtil('', this.options.modalBackdrop);

        window.focusHandler.saveFocusState('ajax-modal');

        this._openModal(pseudoModal);

        pseudoModal.getModal().addEventListener('shown.bs.modal', () => {
            this._isModalOpening = false;
        });

        pseudoModal.getModal().addEventListener('hidden.bs.modal', () => {
            this._isModalOpening = false;
            window.focusHandler.resumeFocusState('ajax-modal');
        });

        const modalBodyEl = pseudoModal._modal.querySelector(`.${PSEUDO_MODAL_TEMPLATE_CONTENT_CLASS}`);
        modalBodyEl.classList.add(this.options.centerLoadingIndicatorClass);

        this._loadModalContent(pseudoModal, modalBodyEl);
    }

    /**
     * Opens the modal and triggers the initialising process by calling _onOpen
     * This does not contain content yet!
     *
     * @param {PseudoModalUtil} pseudoModalUtil
     * @private
     */
    _openModal(pseudoModalUtil) {
        const modalClasses = [this.el.getAttribute(this.options.modalClassAttribute), this.options.modalClass];
        pseudoModalUtil.open(this._onModalOpen.bind(this, pseudoModalUtil, modalClasses), 0);
    }

    /**
     * Sets up a loading indicator into the given modalBodyEl, sends a request to load the HTML content
     * and sets the new content into the modal.
     *
     * @param {PseudoModalUtil} pseudoModalUtil
     * @param {HTMLElement} modalBodyEl
     * @private
     */
    _loadModalContent(pseudoModalUtil, modalBodyEl) {
        const loadingIndicatorUtil = new LoadingIndicatorUtil(modalBodyEl);
        loadingIndicatorUtil.create();

        const url = this.el.getAttribute(this.options.urlAttribute);

        modalBodyEl.classList.add(this.options.centerLoadingIndicatorClass);

        fetch(url, {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        })
            .then((response) => {
                if (!response.ok) {
                    throw new Error(`Request failed with status ${response.status}`);
                }

                return response.text();
            })
            .then(
                response => this._processResponse(response, loadingIndicatorUtil, pseudoModalUtil, modalBodyEl),
                () => this._processError(loadingIndicatorUtil, pseudoModalUtil, modalBodyEl),
            );
    }

    /**
     * Processes the response by removing the loading indicator, updating the modal content and removing the "loading"
     * class, which centers the loading indicator.
     *
     * @param {string} response
     * @param {LoadingIndicatorUtil} loadingIndicatorUtil
     * @param {PseudoModalUtil} pseudoModalUtil
     * @param {HTMLElement} modalBodyEl
     * @private
     */
    _processResponse(response, loadingIndicatorUtil, pseudoModalUtil, modalBodyEl) {
        loadingIndicatorUtil.remove();
        pseudoModalUtil.updateContent(response, this._renderBackButton.bind(this, pseudoModalUtil));
        
        // Initialize plugins only within the modal
        const modal = pseudoModalUtil.getModal();
        window.PluginManager.initializePluginsInParentElement(modal);
        
        modalBodyEl.classList.remove(this.options.centerLoadingIndicatorClass);
    }

    /**
     * Replaces the loading indicator with an error message when the modal content could not be loaded.
     *
     * @param {LoadingIndicatorUtil} loadingIndicatorUtil
     * @param {PseudoModalUtil} pseudoModalUtil
     * @param {HTMLElement} modalBodyEl
     * @private
     */
    _processError(loadingIndicatorUtil, pseudoModalUtil, modalBodyEl) {
        const errorTemplate = document.querySelector('.js-pseudo-modal-error-template');

        loadingIndicatorUtil.remove();
        pseudoModalUtil.updateContent(errorTemplate?.innerHTML ?? '');

        modalBodyEl.classList.remove(this.options.centerLoadingIndicatorClass);
    }

    /**
     * Renders a back button into the modal if the `data-prev-url` attribute is set.
     * The `data-prev-url` attribute can be set if an AJAX modal link (`data-ajax-modal="true"`) is inside an already opened AJAX modal.
     * When the new AJAX modal is opened, the back button will then re-open the previous modal.
     *
     * @see https://getbootstrap.com/docs/5.3/components/modal/#toggle-between-modals
     * @param pseudoModalUtil
     * @private
     */
    _renderBackButton(pseudoModalUtil) {
        const prevUrl = this.el.getAttribute(this.options.prevUrlAttribute);

        if (!prevUrl) {
            return;
        }

        const buttonTemplate = document.querySelector('.js-pseudo-modal-back-btn-template');
        if (!buttonTemplate) {
            return;
        }

        const backButton = buttonTemplate.content.cloneNode(true);
        if (!backButton.children.length) {
            return;
        }

        backButton.children[0].setAttribute('href', prevUrl);
        backButton.children[0].setAttribute('data-url', prevUrl);
        backButton.children[0].style.marginLeft = '20px';

        const modalBodyEl = pseudoModalUtil._modal.querySelector(`.${PSEUDO_MODAL_TEMPLATE_CONTENT_CLASS}`);
        modalBodyEl.prepend(backButton);
    }

    /**
     * Will be executed once the modal is done opening.
     *
     * @param {PseudoModalUtil} pseudoModalUtil
     * @param {Array<String>} classes
     * @private
     */
    _onModalOpen(pseudoModalUtil, classes) {
        const modal = pseudoModalUtil.getModal();
        modal.classList.add(...classes);

        window.PluginManager.initializePluginsInParentElement(modal);

        this.$emitter.publish('ajaxModalOpen', { modal });
    }
}
