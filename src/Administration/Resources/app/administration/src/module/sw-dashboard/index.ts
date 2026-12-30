/* eslint-disable sw-deprecation-rules/private-feature-declarations */

Shopware.Component.register('sw-dashboard-statistics', () => import('./component/sw-dashboard-statistics'));
Shopware.Component.register('sw-dashboard-news', () => import('./component/sw-dashboard-news'));
Shopware.Component.register('sw-dashboard-news-highlight', () => import('./component/sw-dashboard-news-highlight'));
Shopware.Component.register('sw-dashboard-news-row', () => import('./component/sw-dashboard-news-row'));
Shopware.Component.register('sw-dashboard-news-category', () => import('./component/sw-dashboard-news-category'));
Shopware.Component.register('sw-dashboard-news-list', () => import('./component/sw-dashboard-news-list'));
Shopware.Component.register('sw-dashboard-index', () => import('./page/sw-dashboard-index'));
Shopware.Component.register('sw-dashboard-news-page', () => import('./page/sw-dashboard-news-page'));
/* eslint-enable sw-deprecation-rules/private-feature-declarations */

/**
 * @sw-package after-sales
 *
 * @private
 */
Shopware.Module.register('sw-dashboard', {
    type: 'core',
    name: 'dashboard',
    title: 'sw-dashboard.general.mainMenuItemGeneral',
    description: 'sw-dashboard.general.descriptionTextModule',
    version: '1.0.0',
    targetVersion: '1.0.0',
    color: 'var(--sw-color-module-brand-default)',
    icon: 'regular-dashboard',
    favicon: 'icon-module-dashboard.svg',

    routes: {
        index: {
            components: {
                default: 'sw-dashboard-index',
            },
            path: 'index',
        },
        news: {
            component: 'sw-dashboard-news-page',
            path: 'news',
            meta: {
                parentPath: 'sw.dashboard.index',
            },
            beforeEnter: () => Shopware.Feature.isActive('DASHBOARD_NEWS') || { name: 'sw.dashboard.index' },
        },
    },

    navigation: [
        {
            id: 'sw-dashboard',
            label: 'sw-dashboard.general.mainMenuItemGeneral',
            color: 'var(--sw-color-module-brand-default)',
            icon: 'regular-dashboard',
            path: 'sw.dashboard.index',
            position: 10,
        },
    ],
});
