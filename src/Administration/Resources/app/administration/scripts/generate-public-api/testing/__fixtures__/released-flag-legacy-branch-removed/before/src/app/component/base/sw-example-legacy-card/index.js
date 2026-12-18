import template from './sw-example-legacy-card.html.twig';

/**
 * @sw-package framework
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    methods: {
        onLegacyClick() {
            this.$emit('legacy-click');
        },
    },
};
