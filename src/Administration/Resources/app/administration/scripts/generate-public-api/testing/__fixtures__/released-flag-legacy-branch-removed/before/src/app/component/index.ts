/**
 * @sw-package framework
 * @private
 */
export default () => {
    /* eslint-disable sw-deprecation-rules/private-feature-declarations */
    Shopware.Component.register('sw-example-card', () => import('src/app/component/base/sw-example-card/index'));

    if (!Shopware.Feature.isActive('v6.8.0.0')) {
        Shopware.Component.register(
            'sw-example-legacy-card',
            () => import('src/app/component/base/sw-example-legacy-card/index'),
        );
        Shopware.Component.override(
            'sw-example-card',
            () => import('src/app/component/base/sw-example-card-legacy-badge/index'),
        );
    }
    /* eslint-enable sw-deprecation-rules/private-feature-declarations */
};
