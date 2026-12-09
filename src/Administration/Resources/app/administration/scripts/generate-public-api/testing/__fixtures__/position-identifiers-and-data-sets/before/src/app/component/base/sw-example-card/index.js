import template from './sw-example-card.html.twig';

/**
 * @sw-package framework
 */
export default {
    template,

    data() {
        return {
            item: null,
            items: [],
        };
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            Shopware.ExtensionAPI.publishData({
                id: 'sw-example-card__item',
                path: 'item',
                scope: this,
            });
            Shopware.ExtensionAPI.publishData({
                id: 'sw-example-card__items',
                path: 'items',
                scope: this,
            });
        },
    },
};
