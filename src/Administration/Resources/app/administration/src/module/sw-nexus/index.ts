/**
 * @sw-package framework
 */
import './acl';

/**
 * @private
 */
Shopware.Component.register('sw-nexus-entry-point', () => import('./component/sw-nexus-entry-point'));

/**
 * @private
 */
Shopware.Component.register('sw-nexus-selection', () => import('./component/sw-nexus-selection'));
