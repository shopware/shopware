/**
 * @sw-package framework
 */
Shopware.Module.register('sw-example-reports', {
    type: 'core',
    name: 'example-reports',

    routes: {
        index: {
            component: 'sw-example-reports-list',
            path: 'index',
        },
    },
});
