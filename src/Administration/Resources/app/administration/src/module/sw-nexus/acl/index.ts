/**
 * @sw-package framework
 */
import { NEXUS_APP_NAME } from '../nexus-entry-points';

Shopware.Service('privileges').addPrivilegeMappingEntry({
    category: 'permissions',
    key: 'sw-nexus',
    parent: 'settings',
    roles: {
        viewer: {
            privileges: [`app.${NEXUS_APP_NAME}`],
            dependencies: [`app.${NEXUS_APP_NAME}`],
        },
        // Opens the Nexus wizards from the Admin pages, e.g. the low-stock alert on the product list
        editor: {
            privileges: [],
            dependencies: ['sw-nexus.viewer'],
        },
    },
});
