/**
 * @sw-package fundamentals@discovery
 */
Shopware.Service('privileges').addPrivilegeMappingEntry({
    category: 'permissions',
    parent: 'settings',
    key: 'country',
    roles: {
        viewer: {
            privileges: [
                'country:read',
                'country_state:read',
                'custom_field_set:read',
                'custom_field:read',
                'custom_field_set_relation:read',
                'currency:read',
                'user_config:read',
                /** @deprecated tag:v6.8.0 - Will be removed. Roles that need customer data get it from `customer.viewer`. */
                'customer:read',
                /** @deprecated tag:v6.8.0 - Will be removed. Roles that need customer data get it from `customer.viewer`. */
                'salutation:read',
                /** @deprecated tag:v6.8.0 - Will be removed. Roles that need customer data get it from `customer.viewer`. */
                'customer_address:read',
            ],
            dependencies: [],
        },
        editor: {
            privileges: [
                'country:update',
                'country_state:read',
                'country_state:create',
                'country_state:update',
                'country_state:delete',
            ],
            dependencies: ['country.viewer'],
        },
        creator: {
            privileges: ['country:create'],
            dependencies: ['country.viewer', 'country.editor'],
        },
        deleter: {
            privileges: ['country:delete'],
            dependencies: ['country.viewer'],
        },
    },
});
