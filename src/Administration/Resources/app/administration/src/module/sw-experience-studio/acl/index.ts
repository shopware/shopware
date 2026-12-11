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
            privileges: [
                'content_layout:create',
                // A new page gets its landing page, see the create action of the Overview.
                'landing_page:create',
                'landing_page_sales_channel:create',
            ],
            dependencies: [
                'experience_studio.viewer',
                'experience_studio.editor',
            ],
        },
        deleter: {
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
