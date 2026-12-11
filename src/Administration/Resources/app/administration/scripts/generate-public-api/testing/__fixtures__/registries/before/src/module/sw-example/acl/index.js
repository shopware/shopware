Shopware.Service('privileges')
    .addPrivilegeMappingEntry({
        category: 'permissions',
        parent: 'examples',
        key: 'example',
        roles: {
            viewer: {
                privileges: ['example:read'],
                dependencies: [],
            },
            editor: {
                privileges: ['example:update'],
                dependencies: ['example.viewer'],
            },
            deleter: {
                privileges: ['example:delete'],
                dependencies: ['example.viewer'],
            },
        },
    })
    .addPrivilegeMappingEntry({
        category: 'additional_permissions',
        parent: null,
        key: 'example_settings',
        roles: {
            viewer: {
                privileges: ['system_config:read'],
                dependencies: [],
            },
        },
    });
