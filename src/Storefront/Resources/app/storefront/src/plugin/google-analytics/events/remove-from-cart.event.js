import AnalyticsEvent from 'src/plugin/google-analytics/analytics-event';
import LineItemHelper from 'src/plugin/google-analytics/line-item.helper';

export default class RemoveFromCart extends AnalyticsEvent
{
    /* eslint-disable no-unused-vars */
    /**
     * @param {string} controllerName @deprecated tag:v6.8.0 - Will be removed, use activeRoute instead.
     * @param {string} actionName @deprecated tag:v6.8.0 - Will be removed, use activeRoute instead.
     * @param {string} activeRoute
     * @returns {boolean}
     */
    supports(controllerName, actionName, activeRoute) {
        return true;
    }
    /* eslint-enable no-unused-vars */

    execute() {
        document.addEventListener('click', this._onRemoveFromCart.bind(this));
    }

    _onRemoveFromCart(event) {
        if (!this.active) {
            return;
        }

        const removeButton = event.target.closest('.line-item-remove-button');
        if (!removeButton) {
            return;
        }

        // despite its name, the attribute holds the line item id, which a Store API client or an
        // extension can set to something other than the product id
        const lineItemId = removeButton.getAttribute('data-product-id');
        if (!lineItemId) {
            return;
        }

        const hiddenLineItem = LineItemHelper.findLineItemElement(
            lineItemId,
            removeButton.closest('.offcanvas') ?? document,
        );
        if (!hiddenLineItem) {
            return;
        }

        const item = LineItemHelper.getLineItem(hiddenLineItem);

        this.pushEvent('remove_from_cart', {
            'currency': LineItemHelper.getAdditionalProperties().currency,
            'value': (parseFloat(item.price) || 0) * (parseInt(item.quantity, 10) || 1),
            'items': [item],
        });
    }
}
