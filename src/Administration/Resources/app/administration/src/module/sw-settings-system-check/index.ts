import './acl';
import './service';

/**
 * @sw-package framework
 */

/**
 * @private
 */
Shopware.Component.register('sw-settings-system-check-index', () => import('./page/sw-settings-system-check-index'));

/**
 * @private
 */
Shopware.Component.register(
    'sw-settings-system-check-check-row',
    () => import('./component/sw-settings-system-check-check-row'),
);

/**
 * @private
 */
Shopware.Component.register(
    'sw-settings-system-check-check-details',
    () => import('./component/sw-settings-system-check-check-details'),
);

/**
 * @private
 */
Shopware.Component.register(
    'sw-settings-system-check-check-default',
    () => import('./component/sw-settings-system-check-check-default'),
);

/**
 * @private
 */
Shopware.Component.register(
    'sw-settings-system-check-section',
    () => import('./component/sw-settings-system-check-section'),
);

/**
 * @private
 */
Shopware.Component.register('sw-settings-system-check-values', () => import('./component/sw-settings-system-check-values'));

/**
 * @private
 */
Shopware.Component.register(
    'sw-settings-system-check-request',
    () => import('./component/sw-settings-system-check-request'),
);

/**
 * @private
 */

/**
 * @private
 */
Shopware.Component.register(
    'sw-settings-system-check-app-url',
    () => import('./component/sw-settings-system-check-app-url'),
);

/**
 * @private
 */
Shopware.Component.register(
    'sw-settings-system-check-administration',
    () => import('./component/sw-settings-system-check-administration'),
);

/**
 * @private
 */
Shopware.Component.register(
    'sw-settings-system-check-storefront-pages',
    () => import('./component/sw-settings-system-check-storefront-pages'),
);

/**
 * @private
 */
Shopware.Component.register(
    'sw-settings-system-check-locales',
    () => import('./component/sw-settings-system-check-locales'),
);

/**
 * @private
 */
Shopware.Component.register(
    'sw-settings-system-check-shop-id',
    () => import('./component/sw-settings-system-check-shop-id'),
);

/**
 * @private
 */
Shopware.Component.register(
    'sw-settings-system-check-app-system',
    () => import('./component/sw-settings-system-check-app-system'),
);

/**
 * @private
 */
Shopware.Module.register('sw-settings-system-check', {
    type: 'core',
    name: 'system-check',
    title: 'sw-settings-system-check.general.title',
    description: 'sw-settings-system-check.general.description',
    color: 'var(--sw-color-module-neutral-default)',
    icon: 'regular-heart',
    favicon: 'icon-module-settings.svg',

    routes: {
        index: {
            component: 'sw-settings-system-check-index',
            path: 'index',
            meta: {
                parentPath: 'sw.settings.index.system',
                privilege: 'system.system_check',
            },
        },
    },

    settingsItem: {
        group: 'system',
        to: 'sw.settings.system.check.index',
        icon: 'regular-heart',
        privilege: 'system.system_check',
    },
});
