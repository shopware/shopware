/**
 * @sw-package inventory
 */
Shopware.Service('privileges').addPrivilegeMappingEntry({
    category: 'permissions',
    parent: 'settings',
    key: 'tag',
    roles: {
        viewer: {
            privileges: [
                'tag:read',
                /** @deprecated tag:v6.8.0 - Will be removed. The tag list and assignments check only the areas the user can read. */
                'product:read',
                /** @deprecated tag:v6.8.0 - Will be removed. The tag list and assignments check only the areas the user can read. */
                'order:read',
                /** @deprecated tag:v6.8.0 - Will be removed. The tag list and assignments check only the areas the user can read. */
                'customer:read',
                /** @deprecated tag:v6.8.0 - Will be removed. The tag list and assignments check only the areas the user can read. */
                'media:read',
                /** @deprecated tag:v6.8.0 - Will be removed. The tag list and assignments check only the areas the user can read. */
                'newsletter_recipient:read',
                /** @deprecated tag:v6.8.0 - Will be removed. The tag list and assignments check only the areas the user can read. */
                'shipping_method:read',
                /** @deprecated tag:v6.8.0 - Will be removed. The tag list and assignments check only the areas the user can read. */
                'landing_page:read',
                /** @deprecated tag:v6.8.0 - Will be removed. The tag list and assignments check only the areas the user can read. */
                'product_tag:read',
                /** @deprecated tag:v6.8.0 - Will be removed. The tag list and assignments check only the areas the user can read. */
                'order_tag:read',
                /** @deprecated tag:v6.8.0 - Will be removed. The tag list and assignments check only the areas the user can read. */
                'customer_tag:read',
                /** @deprecated tag:v6.8.0 - Will be removed. The tag list and assignments check only the areas the user can read. */
                'media_tag:read',
                /** @deprecated tag:v6.8.0 - Will be removed. The tag list and assignments check only the areas the user can read. */
                'newsletter_recipient_tag:read',
                /** @deprecated tag:v6.8.0 - Will be removed. The tag list and assignments check only the areas the user can read. */
                'shipping_method_tag:read',
                /** @deprecated tag:v6.8.0 - Will be removed. The tag list and assignments check only the areas the user can read. */
                'landing_page_tag:read',
            ],
            dependencies: [],
        },
        editor: {
            privileges: [
                'tag:update',
                'product_tag:create',
                'product_tag:update',
                'product_tag:delete',
                'category_tag:create',
                'category_tag:update',
                'category_tag:delete',
                'order_tag:create',
                'order_tag:update',
                'order_tag:delete',
                'customer_tag:create',
                'customer_tag:update',
                'customer_tag:delete',
                'media_tag:create',
                'media_tag:update',
                'media_tag:delete',
                'newsletter_recipient_tag:create',
                'newsletter_recipient_tag:update',
                'newsletter_recipient_tag:delete',
                'shipping_method_tag:create',
                'shipping_method_tag:update',
                'shipping_method_tag:delete',
                'landing_page_tag:create',
                'landing_page_tag:update',
                'landing_page_tag:delete',
            ],
            dependencies: ['tag.viewer'],
        },
        creator: {
            privileges: ['tag:create'],
            dependencies: ['tag.viewer', 'tag.editor'],
        },
        deleter: {
            privileges: [
                'tag:delete',
                'product_tag:delete',
                'category_tag:delete',
                'order_tag:delete',
                'customer_tag:delete',
                'media_tag:delete',
                'newsletter_recipient_tag:delete',
                'shipping_method_tag:delete',
                'landing_page_tag:delete',
            ],
            dependencies: ['tag.viewer'],
        },
    },
});
