import template from './sw-example-card.html.twig';

/**
 * @sw-package framework
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    props: {
        title: {
            type: String,
            required: false,
            default: '',
        },
    },
};
