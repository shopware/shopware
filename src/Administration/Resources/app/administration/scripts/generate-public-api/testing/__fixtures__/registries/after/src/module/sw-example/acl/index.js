Shopware.Service('privileges')
    .addPrivilegeMappingEntry({
        category: 'permissions',
        parent: 'examples',
        key: 'example',
        roles: {
            viewer: {
                privileges: ['example:read', Shopware.Service('privileges').getPrivileges('media.viewer')],
                dependencies: [],
            },
            /**
             * @deprecated tag:v6.8.0 - Will be removed. Use example.creator instead.
             */
            editor: {
                privileges: ['example:update'],
                dependencies: ['example.viewer'],
            },
            creator: {
                privileges: ['example:create', 'example:update'],
                dependencies: ['example.viewer'],
            },
        },
    })
    .addPrivilegeMappingEntry({
        category: 'additional_permissions',
        parent: 'settings',
        key: 'example_settings',
        roles: {
            viewer: {
                privileges: ['system_config:read'],
                dependencies: [],
            },
        },
    });
