import template from './sw-filter-panel.html.twig';

/**
 * @sw-package checkout
 *
 * Renders the order list's "Order type" filter, a filter type the filter panel does not know itself.
 */
Shopware.Component.override('sw-filter-panel', {
    template,
});
