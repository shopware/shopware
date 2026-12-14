import NativeEventEmitter from 'src/helper/emitter.helper';

// The bootstrap offcanvas class
const OFF_CANVAS_CLASS = 'offcanvas';
// Custom offcanvas class to identify offcanvas created by OffCanvasSingleton
const OFF_CANVAS_JS_CLASS = 'js-offcanvas-singleton';
const OFF_CANVAS_FULLWIDTH_CLASS = 'is-fullwidth';
const OFF_CANVAS_CLOSE_TRIGGER_CLASS = 'js-offcanvas-close';
const REMOVE_OFF_CANVAS_DELAY = 350;
const backgroundAccessibilityStates = new WeakMap();
const offCanvasOptions = new WeakMap();
let closeOnPopState = null;
let historyBackTimeout = null;

function removeOffCanvasHistoryEntry() {
    if (window.history.state !== 'offcanvas-open' || historyBackTimeout) {
        return;
    }

    window.removeEventListener('popstate', closeOnPopState);
    historyBackTimeout = window.setTimeout(() => {
        historyBackTimeout = null;
        window.history.back();
    });
}

/**
 * OffCanvas uses Bootstraps OffCanvas JavaScript implementation
 * @see https://getbootstrap.com/docs/5.2/components/offcanvas
 * @sw-package framework
 */
class OffCanvasSingleton {

    constructor() {
        this.$emitter = new NativeEventEmitter();
    }

    /**
     * Open the offcanvas and its backdrop
     * @param {string} content
     * @param {function|null} callback
     * @param {'left'|'right'|'bottom'} position
     * @param {boolean} closable
     * @param {number} delay
     * @param {boolean} fullwidth
     * @param {array|string} cssClass
     */
    open(content, callback, position, closable, delay, fullwidth, cssClass) {
        if (this._getOpenOffCanvas(position, fullwidth, cssClass, closable)) {
            this.setContent(content, delay);

            if (typeof callback === 'function') {
                callback();
            }

            return;
        }

        // avoid multiple backdrops
        this._removeExistingOffCanvas();

        const offCanvas = this._createOffCanvas(position, fullwidth, cssClass, closable);
        this.setContent(content, delay);
        this._openOffcanvas(offCanvas, callback);
    }

    /**
     * Method to change the content of the already visible OffCanvas
     * @param {string} content
     * @param {number} delay
     */
    setContent(content, delay) {
        const offCanvas = this.getOffCanvas();

        if (!offCanvas[0]) {
            return;
        }

        // The opened offcanvas holds the focus itself as long as it has no focusable content, e.g. while loading.
        const isOffCanvasFocused = document.activeElement === offCanvas[0];

        offCanvas[0].innerHTML = content;

        // register events again
        this._registerEvents(delay);
        this._setAriaAttrs();

        if (isOffCanvasFocused) {
            window.focusHandler.setInitialFocus(offCanvas[0]);
        }
    }

    /**
     * Method to add additional class to the first OffCanvas
     * @param {string} className
     */
    setAdditionalClassName(className) {
        const offCanvas = this.getOffCanvas();
        offCanvas[0].classList.add(className);
    }

    /**
     * Determine list of existing offcanvas
     * @returns {NodeListOf<Element>}
     * @private
     */
    getOffCanvas() {
        return document.querySelectorAll(`.${OFF_CANVAS_JS_CLASS}`);
    }

    /**
     * Close the offcanvas and its backdrop when the browser goes back in history
     * @param {number} delay
     */
    close(delay) {
        const OffCanvasElements = this.getOffCanvas();

        OffCanvasElements.forEach(offCanvas => {
            const offCanvasInstance = bootstrap.Offcanvas.getInstance(offCanvas);
            offCanvasInstance.hide();
        });

        setTimeout(() => {
            this.$emitter.publish('onCloseOffcanvas', {
                offCanvasContent: OffCanvasElements,
            });
        }, delay);
    }

    /**
     * Callback for close button, goes back in browser history to trigger close
     * @returns {void}
     */
    goBackInHistory() {
        window.history.back();
    }

    /**
     * Returns whether any OffCanvas exists or not
     * @returns {boolean}
     */
    exists() {
        return (this.getOffCanvas().length > 0);
    }

    /**
     * Opens the offcanvas and its backdrop
     *
     * @param {HTMLElement} _offCanvas
     * @param {function} callback
     *
     * @private
     */
    _openOffcanvas(_offCanvas, callback) {
        window.focusHandler.saveFocusState('offcanvas');

        this._disableBackgroundAccessibility(_offCanvas);

        // Keep the Bootstrap focus-trap working when the offcanvas is the last element before `</body>`.
        // @todo: Remove when upstream issue https://github.com/twbs/bootstrap/issues/42503 is resolved.
        window.focusHandler._addFocusTrapGuard(_offCanvas);

        _offCanvas.addEventListener('shown.bs.offcanvas', () => {
            window.focusHandler.setInitialFocus(_offCanvas);
        }, { once: true });

        OffCanvasSingleton.bsOffcanvas.show();

        // An OffCanvas that opens right after another one closed reuses its history entry.
        if (historyBackTimeout) {
            window.clearTimeout(historyBackTimeout);
            historyBackTimeout = null;
        } else {
            window.history.pushState('offcanvas-open', '');
        }

        // if a callback function is being injected execute it after opening the OffCanvas
        if (typeof callback === 'function') {
            callback();
        }
    }

    /**
     * Register events
     * @param {number} delay
     * @private
     */
    _registerEvents(delay) {
        const event = 'click';
        const offCanvasElements = this.getOffCanvas();

        // Ensure OffCanvas is removed from the DOM and events are published.
        offCanvasElements.forEach(offCanvas => {
            const onBsClose = () => {
                setTimeout(() => {
                    this._restoreBackgroundState();
                    offCanvas.remove();

                    // @todo: Remove when upstream issue https://github.com/twbs/bootstrap/issues/42503 is resolved.
                    window.focusHandler._removeFocusTrapGuard();
                    window.focusHandler.resumeFocusState('offcanvas');

                    this.$emitter.publish('onCloseOffcanvas', {
                        offCanvasContent: offCanvasElements,
                    });
                }, delay);

                offCanvas.removeEventListener('hide.bs.offcanvas', onBsClose);
            };

            offCanvas.addEventListener('hide.bs.offcanvas', onBsClose);
            offCanvas.addEventListener('hide.bs.offcanvas', removeOffCanvasHistoryEntry);
        });

        window.removeEventListener('popstate', closeOnPopState);
        closeOnPopState = this.close.bind(this, delay);
        window.addEventListener('popstate', closeOnPopState, { once: true });
        const closeTriggers = document.querySelectorAll(`.${OFF_CANVAS_CLOSE_TRIGGER_CLASS}`);
        closeTriggers.forEach(trigger => {
            trigger.addEventListener(event, this.close.bind(this, delay));
        });
    }

    _setAriaAttrs() {
        const offCanvas = this.getOffCanvas()[0];
        const headlineId = 'off-canvas-headline';
        const headline = offCanvas.querySelector(`[data-id="${headlineId}"]`);

        if (headline && !offCanvas.hasAttribute('aria-labelledby')) {
            headline.setAttribute('id', headlineId);
            offCanvas.setAttribute('aria-labelledby', headlineId);
        }
    }

    /**
     * Prevent access to the page behind the offcanvas and preserve its previous state.
     *
     * @param {HTMLElement} offCanvas
     * @private
     */
    _disableBackgroundAccessibility(offCanvas) {
        const backgroundState = [...document.body.children]
            .filter(element => element !== offCanvas)
            .map(element => ({
                element,
                inert: element.inert,
                ariaHidden: element.getAttribute('aria-hidden'),
            }));

        backgroundAccessibilityStates.set(this, backgroundState);

        backgroundState.forEach(({ element }) => {
            element.inert = true;
            element.setAttribute('aria-hidden', 'true');
        });
    }

    /**
     * Restore the page accessibility state from before the offcanvas was opened.
     *
     * @private
     */
    _restoreBackgroundState() {
        const backgroundState = backgroundAccessibilityStates.get(this);

        backgroundState?.forEach(({ element, inert, ariaHidden }) => {
            element.inert = inert;

            if (ariaHidden === null) {
                element.removeAttribute('aria-hidden');

                return;
            }

            element.setAttribute('aria-hidden', ariaHidden);
        });

        backgroundAccessibilityStates.delete(this);
    }

    /**
     * Returns the existing offcanvas element if it is currently open or opening
     * with the same configuration.
     * @param {'left'|'right'|'bottom'} position
     * @param {boolean} fullwidth
     * @param {array|string} cssClass
     * @param {boolean} closable
     * @returns {HTMLElement|null}
     * @private
     */
    _getOpenOffCanvas(position, fullwidth, cssClass, closable) {
        const offCanvas = this.getOffCanvas()[0];
        if (!offCanvas || !offCanvas.matches('.show, .showing') || offCanvas.classList.contains('hiding')) {
            return null;
        }

        const options = offCanvasOptions.get(offCanvas);
        if (!options) {
            return null;
        }

        const cssClasses = Array.isArray(cssClass) ? cssClass : (cssClass ? [cssClass] : []);
        const sameOptions = options.positionClass === this._getPositionClass(position)
            && options.fullwidth === (fullwidth === true)
            && options.closable === (closable !== false)
            && options.cssClasses.length === cssClasses.length
            && options.cssClasses.every((cls, index) => cls === cssClasses[index]);

        return sameOptions ? offCanvas : null;
    }

    /**
     * Remove all existing offcanvas from DOM
     * @private
     */
    _removeExistingOffCanvas() {
        const offCanvasElements = this.getOffCanvas();
        offCanvasElements.forEach(offCanvas => {
            // Properly dispose of Bootstrap Offcanvas instance to clean up backdrop
            const offCanvasInstance = bootstrap.Offcanvas.getInstance(offCanvas);
            if (offCanvasInstance) {
                if (offCanvas.matches('.showing, .hiding')) {
                    offCanvas.dispatchEvent(new Event('transitionend'));
                }

                if (typeof offCanvasInstance.dispose === 'function') {
                    offCanvasInstance.dispose();
                }
            }

            offCanvas.remove();
            // @todo: Remove when upstream issue https://github.com/twbs/bootstrap/issues/42503 is resolved.
            window.focusHandler._removeFocusTrapGuard();
        });

        this._restoreBackgroundState();

        // Clear the singleton reference after disposal
        OffCanvasSingleton.bsOffcanvas = null;
    }

    /**
     * Defines the position of the offcanvas by setting css class
     * @param {'left'|'right'|'bottom'} position
     * @returns {string}
     * @private
     */
    _getPositionClass(position) {
        if (position === 'left') {
            return 'offcanvas-start';
        }

        if (position === 'right') {
            return 'offcanvas-end';
        }

        return `offcanvas-${position}`;
    }

    /**
     * Creates the offcanvas element prototype including all relevant settings,
     * appends it to the DOM and returns the HTMLElement for further processing
     * @param {'left'|'right'|'bottom'} position
     * @param {boolean} fullwidth
     * @param {array|string} cssClass
     * @param {boolean} closable
     * @returns {HTMLElement}
     * @private
     */
    _createOffCanvas(position, fullwidth, cssClass, closable) {
        const offCanvas = document.createElement('div');
        offCanvas.classList.add(OFF_CANVAS_CLASS, OFF_CANVAS_JS_CLASS);
        offCanvas.classList.add(this._getPositionClass(position));
        offCanvas.setAttribute('tabindex', '-1');

        if (fullwidth === true) {
            offCanvas.classList.add(OFF_CANVAS_FULLWIDTH_CLASS);
        }

        if (cssClass) {
            const type = typeof cssClass;

            if (type === 'string') {
                offCanvas.classList.add(cssClass);
            } else if (Array.isArray(cssClass)) {
                cssClass.forEach((value) => {
                    offCanvas.classList.add(value);
                });
            } else {
                throw new Error(`The type "${type}" is not supported. Please pass an array or a string.`);
            }
        }

        document.body.appendChild(offCanvas);

        OffCanvasSingleton.bsOffcanvas = new bootstrap.Offcanvas(offCanvas, {
            // Only use "static" mode (no close via click on backdrop) when "closable" option is explicitly set to "false".
            backdrop: closable === false ? 'static' : true,
        });

        offCanvasOptions.set(offCanvas, {
            positionClass: this._getPositionClass(position),
            fullwidth: fullwidth === true,
            closable: closable !== false,
            cssClasses: Array.isArray(cssClass) ? [...cssClass] : (cssClass ? [cssClass] : []),
        });

        return offCanvas;
    }
}

/**
 * Create the OffCanvas instance.
 * @type {Readonly<OffCanvasSingleton>}
 */
export const OffCanvasInstance = Object.freeze(new OffCanvasSingleton());

export default class OffCanvas {

    /**
     * Open the OffCanvas
     * @param {string} content
     * @param {function|null} callback
     * @param {'left'|'right'|'bottom'} position
     * @param {boolean} closable
     * @param {number} delay
     * @param {boolean} fullwidth
     * @param {array|string} cssClass
     */
    static open(content, callback = null, position = 'left', closable = true, delay = REMOVE_OFF_CANVAS_DELAY, fullwidth = false, cssClass = '') {
        OffCanvasInstance.open(content, callback, position, closable, delay, fullwidth, cssClass);
    }

    /**
     * Change content of visible OffCanvas
     * @param {string} content
     * @param {boolean} closable
     * @param {number} delay
     */
    static setContent(content, closable = true, delay = REMOVE_OFF_CANVAS_DELAY) {
        OffCanvasInstance.setContent(content, closable, delay);
    }

    /**
     * adds an additional class to the offcanvas
     *
     * @param {string} className
     */
    static setAdditionalClassName(className) {
        OffCanvasInstance.setAdditionalClassName(className);
    }

    /**
     * Close the OffCanvas
     * @param {number} delay
     */
    static close(delay = REMOVE_OFF_CANVAS_DELAY) {
        OffCanvasInstance.close(delay);
    }

    /**
     * Returns whether any OffCanvas exists or not
     * @returns {boolean}
     */
    static exists() {
        return OffCanvasInstance.exists();
    }

    /**
     * returns all existing offcanvas elements
     *
     * @returns {NodeListOf<Element>}
     */
    static getOffCanvas() {
        return OffCanvasInstance.getOffCanvas();
    }

    /**
     * Expose constant
     * @returns {number}
     */
    static REMOVE_OFF_CANVAS_DELAY() {
        return REMOVE_OFF_CANVAS_DELAY;
    }
}
