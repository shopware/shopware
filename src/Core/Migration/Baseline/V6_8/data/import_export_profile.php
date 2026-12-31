<?php declare(strict_types=1);

/**
 * The default profiles of the import/export indexed by their technical name.
 */
return [
    'default_category' => [
        'system_default' => 1,
        'source_entity' => 'category',
        'file_type' => 'text/csv',
        'delimiter' => ';',
        'enclosure' => '"',
        'type' => 'import-export',
        'mapping' => [
            [
                'key' => 'id',
                'mappedKey' => 'id',
                'position' => 0,
            ],
            [
                'key' => 'parentId',
                'mappedKey' => 'parent_id',
                'position' => 1,
            ],
            [
                'key' => 'active',
                'mappedKey' => 'active',
                'position' => 2,
            ],
            [
                'key' => 'type',
                'mappedKey' => 'type',
                'position' => 3,
            ],
            [
                'key' => 'visible',
                'mappedKey' => 'visible',
                'position' => 4,
            ],
            [
                'key' => 'translations.DEFAULT.name',
                'mappedKey' => 'name',
                'position' => 5,
            ],
            [
                'key' => 'translations.DEFAULT.externalLink',
                'mappedKey' => 'external_link',
                'position' => 6,
            ],
            [
                'key' => 'translations.DEFAULT.description',
                'mappedKey' => 'description',
                'position' => 7,
            ],
            [
                'key' => 'translations.DEFAULT.metaTitle',
                'mappedKey' => 'meta_title',
                'position' => 8,
            ],
            [
                'key' => 'translations.DEFAULT.metaDescription',
                'mappedKey' => 'meta_description',
                'position' => 9,
            ],
            [
                'key' => 'media.id',
                'mappedKey' => 'media_id',
                'position' => 10,
            ],
            [
                'key' => 'media.url',
                'mappedKey' => 'media_url',
                'position' => 11,
            ],
            [
                'key' => 'media.mediaFolderId',
                'mappedKey' => 'media_folder_id',
                'position' => 12,
            ],
            [
                'key' => 'media.mediaType',
                'mappedKey' => 'media_type',
                'position' => 13,
            ],
            [
                'key' => 'media.translations.DEFAULT.title',
                'mappedKey' => 'media_title',
                'position' => 14,
            ],
            [
                'key' => 'media.translations.DEFAULT.alt',
                'mappedKey' => 'media_alt',
                'position' => 15,
            ],
            [
                'key' => 'cmsPageId',
                'mappedKey' => 'cms_page_id',
                'position' => 16,
            ],
        ],
        'translations' => [
            'en-GB' => [
                'label' => 'Default category',
            ],
            'de-DE' => [
                'label' => 'Standardprofil Kategorie',
            ],
        ],
    ],
    'default_media' => [
        'system_default' => 1,
        'source_entity' => 'media',
        'file_type' => 'text/csv',
        'delimiter' => ';',
        'enclosure' => '"',
        'type' => 'import-export',
        'mapping' => [
            [
                'key' => 'id',
                'mappedKey' => 'id',
                'position' => 0,
            ],
            [
                'key' => 'mediaFolderId',
                'mappedKey' => 'folder_id',
                'position' => 1,
            ],
            [
                'key' => 'url',
                'mappedKey' => 'url',
                'position' => 2,
            ],
            [
                'key' => 'private',
                'mappedKey' => 'private',
                'position' => 3,
            ],
            [
                'key' => 'mediaType',
                'mappedKey' => 'type',
                'position' => 4,
            ],
            [
                'key' => 'translations.DEFAULT.title',
                'mappedKey' => 'title',
                'position' => 5,
            ],
            [
                'key' => 'translations.DEFAULT.alt',
                'mappedKey' => 'alt',
                'position' => 6,
            ],
        ],
        'translations' => [
            'en-GB' => [
                'label' => 'Default media',
            ],
            'de-DE' => [
                'label' => 'Standardprofil Medien',
            ],
        ],
    ],
    'default_product' => [
        'system_default' => 1,
        'source_entity' => 'product',
        'file_type' => 'text/csv',
        'delimiter' => ';',
        'enclosure' => '"',
        'type' => 'import-export',
        'mapping' => [
            [
                'key' => 'id',
                'mappedKey' => 'id',
                'position' => 0,
            ],
            [
                'key' => 'parentId',
                'mappedKey' => 'parent_id',
                'position' => 1,
            ],
            [
                'key' => 'productNumber',
                'mappedKey' => 'product_number',
                'position' => 2,
            ],
            [
                'key' => 'active',
                'mappedKey' => 'active',
                'position' => 3,
            ],
            [
                'key' => 'stock',
                'mappedKey' => 'stock',
                'position' => 4,
            ],
            [
                'key' => 'translations.DEFAULT.name',
                'mappedKey' => 'name',
                'position' => 5,
            ],
            [
                'key' => 'translations.DEFAULT.description',
                'mappedKey' => 'description',
                'position' => 6,
            ],
            [
                'key' => 'price.DEFAULT.net',
                'mappedKey' => 'price_net',
                'position' => 7,
            ],
            [
                'key' => 'price.DEFAULT.gross',
                'mappedKey' => 'price_gross',
                'position' => 8,
            ],
            [
                'key' => 'purchasePrices.DEFAULT.net',
                'mappedKey' => 'purchase_prices_net',
                'position' => 9,
            ],
            [
                'key' => 'purchasePrices.DEFAULT.gross',
                'mappedKey' => 'purchase_prices_gross',
                'position' => 10,
            ],
            [
                'key' => 'tax.id',
                'mappedKey' => 'tax_id',
                'position' => 11,
            ],
            [
                'key' => 'tax.taxRate',
                'mappedKey' => 'tax_rate',
                'position' => 12,
            ],
            [
                'key' => 'tax.name',
                'mappedKey' => 'tax_name',
                'position' => 13,
            ],
            [
                'key' => 'cover.media.id',
                'mappedKey' => 'cover_media_id',
                'position' => 14,
            ],
            [
                'key' => 'cover.media.url',
                'mappedKey' => 'cover_media_url',
                'position' => 15,
            ],
            [
                'key' => 'cover.media.translations.DEFAULT.title',
                'mappedKey' => 'cover_media_title',
                'position' => 16,
            ],
            [
                'key' => 'cover.media.translations.DEFAULT.alt',
                'mappedKey' => 'cover_media_alt',
                'position' => 17,
            ],
            [
                'key' => 'manufacturer.id',
                'mappedKey' => 'manufacturer_id',
                'position' => 18,
            ],
            [
                'key' => 'manufacturer.translations.DEFAULT.name',
                'mappedKey' => 'manufacturer_name',
                'position' => 19,
            ],
            [
                'key' => 'categories',
                'mappedKey' => 'categories',
                'position' => 20,
            ],
            [
                'key' => 'visibilities.all',
                'mappedKey' => 'sales_channel',
                'position' => 21,
            ],
            [
                'key' => 'properties',
                'mappedKey' => 'propertyIds',
                'position' => 22,
            ],
            [
                'key' => 'options',
                'mappedKey' => 'optionIds',
                'position' => 23,
            ],
        ],
        'translations' => [
            'en-GB' => [
                'label' => 'Default product',
            ],
            'de-DE' => [
                'label' => 'Standardprofil Produkt',
            ],
        ],
    ],
    'default_newsletter_recipient' => [
        'system_default' => 1,
        'source_entity' => 'newsletter_recipient',
        'file_type' => 'text/csv',
        'delimiter' => ';',
        'enclosure' => '"',
        'type' => 'import-export',
        'mapping' => [
            [
                'key' => 'id',
                'mappedKey' => 'id',
                'position' => 0,
            ],
            [
                'key' => 'email',
                'mappedKey' => 'email',
                'position' => 1,
            ],
            [
                'key' => 'title',
                'mappedKey' => 'title',
                'position' => 2,
            ],
            [
                'key' => 'salutation.salutationKey',
                'mappedKey' => 'salutation',
                'position' => 3,
            ],
            [
                'key' => 'firstName',
                'mappedKey' => 'first_name',
                'position' => 4,
            ],
            [
                'key' => 'lastName',
                'mappedKey' => 'last_name',
                'position' => 5,
            ],
            [
                'key' => 'zipCode',
                'mappedKey' => 'zip_code',
                'position' => 6,
            ],
            [
                'key' => 'city',
                'mappedKey' => 'city',
                'position' => 7,
            ],
            [
                'key' => 'street',
                'mappedKey' => 'street',
                'position' => 8,
            ],
            [
                'key' => 'status',
                'mappedKey' => 'status',
                'position' => 9,
            ],
            [
                'key' => 'hash',
                'mappedKey' => 'hash',
                'position' => 10,
            ],
            [
                'key' => 'salesChannel.id',
                'mappedKey' => 'sales_channel_id',
                'position' => 11,
            ],
        ],
        'translations' => [
            'en-GB' => [
                'label' => 'Default newsletter recipient',
            ],
            'de-DE' => [
                'label' => 'Standardprofil Newsletter-Empfänger',
            ],
        ],
    ],
    'default_variant_configuration_settings' => [
        'system_default' => 1,
        'source_entity' => 'product_configurator_setting',
        'file_type' => 'text/csv',
        'delimiter' => ';',
        'enclosure' => '"',
        'type' => 'import-export',
        'mapping' => [
            [
                'key' => 'id',
                'mappedKey' => 'id',
                'position' => 0,
            ],
            [
                'key' => 'productId',
                'mappedKey' => 'product_id',
                'position' => 1,
            ],
            [
                'key' => 'optionId',
                'mappedKey' => 'option_id',
                'position' => 2,
            ],
            [
                'key' => 'position',
                'mappedKey' => 'position',
                'position' => 3,
            ],
            [
                'key' => 'media.id',
                'mappedKey' => 'media_id',
                'position' => 4,
            ],
            [
                'key' => 'media.url',
                'mappedKey' => 'media_url',
                'position' => 5,
            ],
            [
                'key' => 'media.mediaFolderId',
                'mappedKey' => 'media_folder_id',
                'position' => 6,
            ],
            [
                'key' => 'media.mediaType',
                'mappedKey' => 'media_type',
                'position' => 7,
            ],
            [
                'key' => 'media.translations.DEFAULT.title',
                'mappedKey' => 'media_title',
                'position' => 8,
            ],
            [
                'key' => 'media.translations.DEFAULT.alt',
                'mappedKey' => 'media_alt',
                'position' => 9,
            ],
            [
                'key' => 'price.DEFAULT.net',
                'mappedKey' => 'price_net',
                'position' => 10,
            ],
            [
                'key' => 'price.DEFAULT.gross',
                'mappedKey' => 'price_gross',
                'position' => 11,
            ],
        ],
        'translations' => [
            'en-GB' => [
                'label' => 'Default variant configuration settings',
            ],
            'de-DE' => [
                'label' => 'Standardprofil Variantenkonfiguration',
            ],
        ],
    ],
    'default_properties' => [
        'system_default' => 1,
        'source_entity' => 'property_group_option',
        'file_type' => 'text/csv',
        'delimiter' => ';',
        'enclosure' => '"',
        'type' => 'import-export',
        'mapping' => [
            [
                'key' => 'id',
                'mappedKey' => 'id',
                'position' => 0,
            ],
            [
                'key' => 'colorHexCode',
                'mappedKey' => 'color_hex_code',
                'position' => 1,
            ],
            [
                'key' => 'translations.DEFAULT.name',
                'mappedKey' => 'name',
                'position' => 2,
            ],
            [
                'key' => 'translations.DEFAULT.position',
                'mappedKey' => 'position',
                'position' => 3,
            ],
            [
                'key' => 'group.id',
                'mappedKey' => 'group_id',
                'position' => 4,
            ],
            [
                'key' => 'group.displayType',
                'mappedKey' => 'group_display_type',
                'position' => 5,
            ],
            [
                'key' => 'group.sortingType',
                'mappedKey' => 'group_sorting_type',
                'position' => 6,
            ],
            [
                'key' => 'group.translations.DEFAULT.name',
                'mappedKey' => 'group_name',
                'position' => 7,
            ],
            [
                'key' => 'group.translations.DEFAULT.description',
                'mappedKey' => 'group_description',
                'position' => 8,
            ],
            [
                'key' => 'group.translations.DEFAULT.position',
                'mappedKey' => 'group_position',
                'position' => 9,
            ],
            [
                'key' => 'media.id',
                'mappedKey' => 'media_id',
                'position' => 10,
            ],
            [
                'key' => 'media.url',
                'mappedKey' => 'media_url',
                'position' => 11,
            ],
            [
                'key' => 'media.mediaFolderId',
                'mappedKey' => 'media_folder_id',
                'position' => 12,
            ],
            [
                'key' => 'media.mediaType',
                'mappedKey' => 'media_type',
                'position' => 13,
            ],
            [
                'key' => 'media.translations.DEFAULT.title',
                'mappedKey' => 'media_title',
                'position' => 14,
            ],
            [
                'key' => 'media.translations.DEFAULT.alt',
                'mappedKey' => 'media_alt',
                'position' => 15,
            ],
        ],
        'translations' => [
            'en-GB' => [
                'label' => 'Default properties',
            ],
            'de-DE' => [
                'label' => 'Standardprofil Eigenschaften',
            ],
        ],
    ],
    'default_cross_selling' => [
        'system_default' => 1,
        'source_entity' => 'product_cross_selling',
        'file_type' => 'text/csv',
        'delimiter' => ';',
        'enclosure' => '"',
        'type' => 'import-export',
        'mapping' => [
            [
                'key' => 'id',
                'mappedKey' => 'id',
                'position' => 0,
            ],
            [
                'key' => 'translations.DEFAULT.name',
                'mappedKey' => 'name',
                'position' => 1,
            ],
            [
                'key' => 'productId',
                'mappedKey' => 'product_id',
                'position' => 2,
            ],
            [
                'key' => 'active',
                'mappedKey' => 'active',
                'position' => 3,
            ],
            [
                'key' => 'position',
                'mappedKey' => 'position',
                'position' => 4,
            ],
            [
                'key' => 'limit',
                'mappedKey' => 'limit',
                'position' => 5,
            ],
            [
                'key' => 'type',
                'mappedKey' => 'type',
                'position' => 6,
            ],
            [
                'key' => 'sortBy',
                'mappedKey' => 'sort_by',
                'position' => 7,
            ],
            [
                'key' => 'sortDirection',
                'mappedKey' => 'sort_direction',
                'position' => 8,
            ],
            [
                'key' => 'assignedProducts',
                'mappedKey' => 'assigned_products',
                'position' => 9,
            ],
        ],
        'translations' => [
            'en-GB' => [
                'label' => 'Default cross-selling',
            ],
            'de-DE' => [
                'label' => 'Standardprofil Cross-Selling',
            ],
        ],
    ],
    'default_customer' => [
        'system_default' => 1,
        'source_entity' => 'customer',
        'file_type' => 'text/csv',
        'delimiter' => ';',
        'enclosure' => '"',
        'type' => 'import-export',
        'mapping' => [
            [
                'key' => 'id',
                'mappedKey' => 'id',
                'position' => 0,
            ],
            [
                'key' => 'salutation.salutationKey',
                'mappedKey' => 'salutation',
                'position' => 1,
            ],
            [
                'key' => 'customerNumber',
                'mappedKey' => 'customer_number',
                'position' => 2,
            ],
            [
                'key' => 'firstName',
                'mappedKey' => 'first_name',
                'position' => 3,
            ],
            [
                'key' => 'lastName',
                'mappedKey' => 'last_name',
                'position' => 4,
            ],
            [
                'key' => 'email',
                'mappedKey' => 'email',
                'position' => 5,
            ],
            [
                'key' => 'active',
                'mappedKey' => 'active',
                'position' => 6,
            ],
            [
                'key' => 'guest',
                'mappedKey' => 'guest',
                'position' => 7,
            ],
            [
                'key' => 'group.translations.DEFAULT.name',
                'mappedKey' => 'customer_group',
                'position' => 8,
            ],
            [
                'key' => 'language.locale.code',
                'mappedKey' => 'language',
                'position' => 9,
            ],
            [
                'key' => 'salesChannel.translations.DEFAULT.name',
                'mappedKey' => 'sales_channel',
                'position' => 10,
            ],
            [
                'key' => 'defaultPaymentMethod.translations.DEFAULT.name',
                'mappedKey' => 'payment_method',
                'position' => 11,
            ],
            [
                'key' => 'defaultBillingAddress.id',
                'mappedKey' => 'billing_id',
                'position' => 12,
            ],
            [
                'key' => 'defaultBillingAddress.salutation.salutationKey',
                'mappedKey' => 'billing_salutation',
                'position' => 13,
            ],
            [
                'key' => 'defaultBillingAddress.title',
                'mappedKey' => 'billing_title',
                'position' => 14,
            ],
            [
                'key' => 'defaultBillingAddress.firstName',
                'mappedKey' => 'billing_first_name',
                'position' => 15,
            ],
            [
                'key' => 'defaultBillingAddress.lastName',
                'mappedKey' => 'billing_last_name',
                'position' => 16,
            ],
            [
                'key' => 'defaultBillingAddress.company',
                'mappedKey' => 'billing_company',
                'position' => 17,
            ],
            [
                'key' => 'defaultBillingAddress.street',
                'mappedKey' => 'billing_street',
                'position' => 18,
            ],
            [
                'key' => 'defaultBillingAddress.zipcode',
                'mappedKey' => 'billing_zipcode',
                'position' => 19,
            ],
            [
                'key' => 'defaultBillingAddress.city',
                'mappedKey' => 'billing_city',
                'position' => 20,
            ],
            [
                'key' => 'defaultBillingAddress.country.iso',
                'mappedKey' => 'billing_country',
                'position' => 21,
            ],
            [
                'key' => 'defaultBillingAddress.phoneNumber',
                'mappedKey' => 'billing_phone_number',
                'position' => 22,
            ],
            [
                'key' => 'defaultShippingAddress.id',
                'mappedKey' => 'shipping_id',
                'position' => 23,
            ],
            [
                'key' => 'defaultShippingAddress.salutation.salutationKey',
                'mappedKey' => 'shipping_salutation',
                'position' => 24,
            ],
            [
                'key' => 'defaultShippingAddress.title',
                'mappedKey' => 'shipping_title',
                'position' => 25,
            ],
            [
                'key' => 'defaultShippingAddress.firstName',
                'mappedKey' => 'shipping_first_name',
                'position' => 26,
            ],
            [
                'key' => 'defaultShippingAddress.lastName',
                'mappedKey' => 'shipping_last_name',
                'position' => 27,
            ],
            [
                'key' => 'defaultShippingAddress.company',
                'mappedKey' => 'shipping_company',
                'position' => 28,
            ],
            [
                'key' => 'defaultShippingAddress.street',
                'mappedKey' => 'shipping_street',
                'position' => 29,
            ],
            [
                'key' => 'defaultShippingAddress.zipcode',
                'mappedKey' => 'shipping_zipcode',
                'position' => 30,
            ],
            [
                'key' => 'defaultShippingAddress.city',
                'mappedKey' => 'shipping_city',
                'position' => 31,
            ],
            [
                'key' => 'defaultShippingAddress.country.iso',
                'mappedKey' => 'shipping_country',
                'position' => 32,
            ],
            [
                'key' => 'defaultShippingAddress.phoneNumber',
                'mappedKey' => 'shipping_phone_number',
                'position' => 33,
            ],
            [
                'key' => 'accountType',
                'mappedKey' => 'account_type',
            ],
        ],
        'translations' => [
            'en-GB' => [
                'label' => 'Default customer',
            ],
            'de-DE' => [
                'label' => 'Standardprofil Kunde',
            ],
        ],
    ],
    'default_promotion_codes' => [
        'system_default' => 1,
        'source_entity' => 'promotion_individual_code',
        'file_type' => 'text/csv',
        'delimiter' => ';',
        'enclosure' => '"',
        'type' => 'import-export',
        'mapping' => [
            [
                'key' => 'id',
                'mappedKey' => 'id',
                'position' => 0,
            ],
            [
                'key' => 'promotionId',
                'mappedKey' => 'promotion_id',
                'position' => 1,
            ],
            [
                'key' => 'code',
                'mappedKey' => 'code',
                'position' => 2,
            ],
        ],
        'translations' => [
            'en-GB' => [
                'label' => 'Default promotion codes',
            ],
            'de-DE' => [
                'label' => 'Standardprofil Aktionscodes',
            ],
        ],
    ],
    'default_orders' => [
        'system_default' => 1,
        'source_entity' => 'order',
        'file_type' => 'text/csv',
        'delimiter' => ';',
        'enclosure' => '"',
        'type' => 'export',
        'mapping' => [
            [
                'key' => 'id',
                'mappedKey' => 'id',
                'position' => 0,
            ],
            [
                'key' => 'orderNumber',
                'mappedKey' => 'order_number',
                'position' => 1,
            ],
            [
                'key' => 'salesChannelId',
                'mappedKey' => 'sales_channel_id',
                'position' => 2,
            ],
            [
                'key' => 'orderCustomer.firstName',
                'mappedKey' => 'customer_firstname',
                'position' => 3,
            ],
            [
                'key' => 'orderCustomer.lastName',
                'mappedKey' => 'customer_lastname',
                'position' => 4,
            ],
            [
                'key' => 'orderCustomer.email',
                'mappedKey' => 'customer_email',
                'position' => 5,
            ],
            [
                'key' => 'billingAddress.street',
                'mappedKey' => 'billing_address_street',
                'position' => 6,
            ],
            [
                'key' => 'billingAddress.zipcode',
                'mappedKey' => 'billing_address_zipcode',
                'position' => 7,
            ],
            [
                'key' => 'billingAddress.city',
                'mappedKey' => 'billing_address_city',
                'position' => 8,
            ],
            [
                'key' => 'billingAddress.company',
                'mappedKey' => 'billing_address_company',
                'position' => 9,
            ],
            [
                'key' => 'billingAddress.department',
                'mappedKey' => 'billing_address_department',
                'position' => 10,
            ],
            [
                'key' => 'billingAddress.countryId',
                'mappedKey' => 'billing_address_country_id',
                'position' => 11,
            ],
            [
                'key' => 'billingAddress.countryStateId',
                'mappedKey' => 'billing_address_country_state_id',
                'position' => 12,
            ],
            [
                'key' => 'deliveries.shippingOrderAddress.street',
                'mappedKey' => 'shipping_address_street',
                'position' => 13,
            ],
            [
                'key' => 'deliveries.shippingOrderAddress.zipcode',
                'mappedKey' => 'shipping_address_zipcode',
                'position' => 14,
            ],
            [
                'key' => 'deliveries.shippingOrderAddress.city',
                'mappedKey' => 'shipping_address_city',
                'position' => 15,
            ],
            [
                'key' => 'deliveries.shippingOrderAddress.company',
                'mappedKey' => 'shipping_address_company',
                'position' => 16,
            ],
            [
                'key' => 'deliveries.shippingOrderAddress.department',
                'mappedKey' => 'shipping_address_department',
                'position' => 17,
            ],
            [
                'key' => 'deliveries.shippingOrderAddress.countryId',
                'mappedKey' => 'shipping_address_country_id',
                'position' => 18,
            ],
            [
                'key' => 'deliveries.shippingOrderAddress.countryStateId',
                'mappedKey' => 'shipping_address_country_state_id',
                'position' => 19,
            ],
            [
                'key' => 'amountTotal',
                'mappedKey' => 'amount_total',
                'position' => 20,
            ],
            [
                'key' => 'stateId',
                'mappedKey' => 'order_state_id',
                'position' => 21,
            ],
            [
                'key' => 'lineItems',
                'mappedKey' => 'line_items',
                'position' => 22,
            ],
            [
                'key' => 'orderDateTime',
                'mappedKey' => 'order_date_time',
                'position' => 23,
            ],
        ],
        'translations' => [
            'en-GB' => [
                'label' => 'Default orders',
            ],
            'de-DE' => [
                'label' => 'Standardprofil Bestellungen',
            ],
        ],
    ],
    'default_advanced_prices' => [
        'system_default' => 1,
        'source_entity' => 'product_price',
        'file_type' => 'text/csv',
        'delimiter' => ';',
        'enclosure' => '"',
        'type' => 'import-export',
        'mapping' => [
            [
                'key' => 'id',
                'mappedKey' => 'id',
                'position' => 0,
            ],
            [
                'key' => 'productId',
                'mappedKey' => 'product_id',
                'position' => 1,
            ],
            [
                'key' => 'ruleId',
                'mappedKey' => 'rule_id',
                'position' => 2,
            ],
            [
                'key' => 'price.DEFAULT.net',
                'mappedKey' => 'price_net',
                'position' => 3,
            ],
            [
                'key' => 'price.DEFAULT.gross',
                'mappedKey' => 'price_gross',
                'position' => 4,
            ],
            [
                'key' => 'quantityStart',
                'mappedKey' => 'quantity_start',
                'position' => 5,
            ],
            [
                'key' => 'quantityEnd',
                'mappedKey' => 'quantity_end',
                'position' => 6,
            ],
        ],
        'translations' => [
            'en-GB' => [
                'label' => 'Default advanced prices',
            ],
            'de-DE' => [
                'label' => 'Standardprofil Erweiterte Preise',
            ],
        ],
    ],
    'default_promotion_discounts' => [
        'system_default' => 1,
        'source_entity' => 'promotion_discount',
        'file_type' => 'text/csv',
        'delimiter' => ';',
        'enclosure' => '"',
        'type' => 'import-export',
        'mapping' => [
            [
                'key' => 'id',
                'mappedKey' => 'id',
                'position' => 0,
            ],
            [
                'key' => 'promotionId',
                'mappedKey' => 'promotion_id',
                'position' => 1,
            ],
            [
                'key' => 'scope',
                'mappedKey' => 'scope',
                'position' => 2,
            ],
            [
                'key' => 'type',
                'mappedKey' => 'type',
                'position' => 3,
            ],
            [
                'key' => 'value',
                'mappedKey' => 'value',
                'position' => 4,
            ],
            [
                'key' => 'considerAdvancedRules',
                'mappedKey' => 'consider_advanced_rules',
                'position' => 5,
            ],
            [
                'key' => 'maxValue',
                'mappedKey' => 'max_value',
                'position' => 6,
            ],
            [
                'key' => 'sorterKey',
                'mappedKey' => 'sorter_key',
                'position' => 7,
                'useDefaultValue' => true,
                'defaultValue' => 'PRICE_ASC',
            ],
            [
                'key' => 'applierKey',
                'mappedKey' => 'applier_key',
                'position' => 8,
                'useDefaultValue' => true,
                'defaultValue' => 'ALL',
            ],
            [
                'key' => 'usageKey',
                'mappedKey' => 'usage_key',
                'position' => 9,
                'useDefaultValue' => true,
                'defaultValue' => 'ALL',
            ],
            [
                'key' => 'pickerKey',
                'mappedKey' => 'picker_key',
                'position' => 10,
            ],
            [
                'key' => 'discountRules',
                'mappedKey' => 'discount_rules',
                'position' => 11,
            ],
        ],
        'translations' => [
            'en-GB' => [
                'label' => 'Default promotion discounts',
            ],
            'de-DE' => [
                'label' => 'Standardprofil Aktionsrabatte',
            ],
        ],
    ],
];
