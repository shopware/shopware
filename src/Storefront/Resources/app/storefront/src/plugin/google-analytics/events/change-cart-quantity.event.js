import SessionStorage from 'src/helper/storage/session-storage.helper';
import EventAwareAnalyticsEvent from 'src/plugin/google-analytics/event-aware-analytics-event';
import LineItemHelper from 'src/plugin/google-analytics/line-item.helper';

const PENDING_CHANGES_KEY = 'swGaPendingQuantityChanges';

/**
 * Reports a changed line item quantity as `add_to_cart` or `remove_from_cart` with the difference.
 *
 * The server can adjust or reject the requested quantity, so the quantity before the change is
 * remembered and compared with the next cart the server renders.
 */
export default class ChangeCartQuantityEvent extends EventAwareAnalyticsEvent
{
    /**
     * @returns {boolean}
     */
    supports() {
        // the off-canvas cart opens on any page, and a pending change must not outlive the next one
        return true;
    }

    execute() {
        super.execute();
        this._reportPendingChanges(document);

        document.addEventListener('submit', event => this._onSubmit(event.target));
    }

    /**
     * @return string
     */
    getPluginName() {
        return 'OffCanvasCart';
    }

    getEvents() {
        return {
            'beforeFireRequest': event => this._rememberQuantity(event.detail.form),
            // the suffix keeps this listener when a `once` listener of the same event unsubscribes, such as the reorder
            'offCanvasOpened.changeCartQuantity': event => {
                this._reportPendingChanges(new DOMParser().parseFromString(event.detail.response, 'text/html'));
            },
        };
    }

    /**
     * @param {HTMLFormElement} form
     * @private
     */
    _onSubmit(form) {
        // A change that is still pending has failed. The added product reports its own `add_to_cart`.
        if (form.matches('[data-add-to-cart]')) {
            SessionStorage.removeItem(PENDING_CHANGES_KEY);
        }

        this._rememberQuantity(form);
    }

    /**
     * @param {HTMLFormElement|undefined} form
     * @private
     */
    _rememberQuantity(form) {
        const lineItemId = form?.dataset.lineItemId;
        if (!this.active || !lineItemId) {
            return;
        }

        const lineItem = LineItemHelper.findLineItemElement(lineItemId, this._cart);
        if (!lineItem) {
            return;
        }

        // a second line item can be submitted before the page of the first one has loaded
        SessionStorage.setItem(PENDING_CHANGES_KEY, JSON.stringify({
            ...this._getPendingChanges(),
            [lineItemId]: lineItem.getAttribute('data-quantity'),
        }));
    }

    /**
     * @param {Document} cart the page or the off-canvas cart the server rendered last
     * @private
     */
    _reportPendingChanges(cart) {
        // kept, as the page behind the off-canvas cart still shows the quantities from before
        this._cart = cart;

        const pendingChanges = this._getPendingChanges();
        SessionStorage.removeItem(PENDING_CHANGES_KEY);

        if (!this.active) {
            return;
        }

        Object.entries(pendingChanges).forEach(([lineItemId, previousQuantity]) => {
            const lineItem = LineItemHelper.findLineItemElement(lineItemId, cart);
            const difference = Number(lineItem?.getAttribute('data-quantity')) - Number(previousQuantity);
            if (!lineItem || !difference) {
                return;
            }

            const item = { ...LineItemHelper.getLineItem(lineItem), quantity: Math.abs(difference) };

            this.pushEvent(difference > 0 ? 'add_to_cart' : 'remove_from_cart', {
                'currency': lineItem.closest('.hidden-line-items-information')?.getAttribute('data-currency'),
                'value': (Number(item.price) || 0) * item.quantity,
                'items': [item],
            });
        });
    }

    /**
     * @returns {Object<string, string>} the quantity before the change by line item id
     * @private
     */
    _getPendingChanges() {
        try {
            return JSON.parse(SessionStorage.getItem(PENDING_CHANGES_KEY)) ?? {};
        } catch {
            return {};
        }
    }
}
