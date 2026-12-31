/**
 * @sw-package framework
 */
Shopware.Service('privileges').addPrivilegeMappingEntry({
    category: 'additional_permissions',
    parent: null,
    key: 'system',
    roles: {
        system_check: {
            privileges: ['system:system_check'],
            dependencies: [],
        },
    },
});
