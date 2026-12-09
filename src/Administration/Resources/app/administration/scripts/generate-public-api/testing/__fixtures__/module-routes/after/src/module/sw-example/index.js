/**
 * @sw-package framework
 */
Shopware.Module.register('sw-example', {
    type: 'core',
    name: 'example',
    title: 'sw-example.general.mainMenuItemGeneral',
    entity: 'example',

    routes: {
        index: {
            component: 'sw-example-grid',
            path: 'index',
            meta: {
                privilege: 'example.viewer',
            },
        },
        detail: {
            component: 'sw-example-detail',
            path: 'detail/:exampleId',
            redirect: { name: 'sw.example.detail.base' },
            meta: {
                parentPath: 'sw.example.index',
                privilege: 'example.viewer',
            },
            children: {
                base: {
                    component: 'sw-example-detail-base',
                    path: 'base',
                },
                reviews: {
                    component: 'sw-example-detail-reviews',
                    path: 'reviews',
                },
            },
        },
    },

    navigation: [
        {
            id: 'sw-example',
            label: 'sw-example.general.mainMenuItemGeneral',
            path: 'sw.example.index',
            parent: 'sw-catalogue',
            privilege: 'example.viewer',
        },
    ],
});
