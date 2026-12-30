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
            component: 'sw-example-list',
            path: 'index',
            meta: {
                privilege: 'example.viewer',
            },
        },
        create: {
            component: 'sw-example-create',
            path: 'create',
            meta: {
                parentPath: 'sw.example.index',
                privilege: 'example.creator',
            },
        },
        /** @deprecated tag:v6.7.0 - Will be removed, use `sw.example.index` instead. */
        legacy: {
            component: 'sw-example-list',
            path: 'legacy',
        },
        detail: {
            component: 'sw-example-detail',
            path: 'detail/:id',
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
        {
            id: 'sw-example-create',
            label: 'sw-example.general.mainMenuItemCreate',
            path: 'sw.example.create',
            parent: 'sw-example',
        },
    ],
});
