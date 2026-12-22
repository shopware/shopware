/**
 * @sw-package discovery
 */
Shopware.Service('privileges').addPrivilegeMappingEntry({
    category: 'permissions',
    parent: 'content',
    key: 'experience_studio',
    roles: {
        viewer: {
            privileges: [
                'content_layout:read',
                'content_workspace:read',
                'property_group:read',
                'property_group_option:read',
                'sales_channel:read',
                'product:read',
                // The preview starts with a product of its sales channel.
                'product_visibility:read',
                'category:read',
                'landing_page:read',
                'product_content_layout:read',
                'category_content_layout:read',
                'landing_page_content_layout:read',
            ],
            dependencies: [],
        },
        editor: {
            privileges: [
                'content_layout:update',
                'content_layout:translate',
                'content_workspace:create',
                'content_workspace:update',
                'product_content_layout:create',
                'product_content_layout:update',
                'product_content_layout:delete',
                'category_content_layout:create',
                'category_content_layout:update',
                'category_content_layout:delete',
                'landing_page_content_layout:create',
                'landing_page_content_layout:update',
                'landing_page_content_layout:delete',
            ],
            dependencies: [
                'experience_studio.viewer',
            ],
        },
        creator: {
            // A new page gets its landing page, which the server creates with the page. The role grants no privilege on
            // landing pages: it would allow any landing page through the generic API.
            privileges: [
                'content_layout:create',
            ],
            dependencies: [
                'experience_studio.viewer',
                'experience_studio.editor',
            ],
        },
        deleter: {
            // The server deletes the assignments of a layout, and with a page the landing page that the Overview created
            // with it. The role grants no privilege on assignments or landing pages: it would allow the change of any of
            // them through the generic API, and only the editor role changes assignments.
            privileges: [
                'content_layout:delete',
                'content_workspace:delete',
            ],
            dependencies: [
                'experience_studio.viewer',
            ],
        },
    },
});
