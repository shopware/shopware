import template from './swag-sample-list.html.twig';

Shopware.Component.register('swag-sample-list', {
    template,

    data() {
        return {
            isLoading: false,
        };
    },

    computed: {
        title() {
            return this.$tc('swag-sample.list.title');
        },
    },
});
