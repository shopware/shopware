<?php declare(strict_types=1);

/**
 * The default media folders indexed by the entity they belong to. The thumbnail sizes are defined as [width, height].
 */
return [
    'product_download' => [
        'name' => 'Product downloads',
        'child_count' => 0,
        'use_parent_configuration' => 0,
        'configuration' => [
            'create_thumbnails' => 0,
            'thumbnail_quality' => 80,
            'keep_aspect_ratio' => 1,
            'private' => 1,
        ],
        'thumbnail_sizes' => [],
    ],
    'category' => [
        'name' => 'Category Media',
        'child_count' => 0,
        'use_parent_configuration' => 0,
        'configuration' => [
            'create_thumbnails' => 1,
            'thumbnail_quality' => 80,
            'keep_aspect_ratio' => 1,
            'private' => 0,
        ],
        'thumbnail_sizes' => [
            [
                400,
                400,
            ],
            [
                800,
                800,
            ],
            [
                1920,
                1920,
            ],
        ],
    ],
    'cms_page' => [
        'name' => 'CMS Media',
        'child_count' => 0,
        'use_parent_configuration' => 0,
        'configuration' => [
            'create_thumbnails' => 1,
            'thumbnail_quality' => 80,
            'keep_aspect_ratio' => 1,
            'private' => 0,
        ],
        'thumbnail_sizes' => [
            [
                400,
                400,
            ],
            [
                800,
                800,
            ],
            [
                1920,
                1920,
            ],
        ],
    ],
    'document' => [
        'name' => 'Document Media',
        'child_count' => 0,
        'use_parent_configuration' => 0,
        'configuration' => [
            'create_thumbnails' => 1,
            'thumbnail_quality' => 80,
            'keep_aspect_ratio' => 1,
            'private' => 1,
        ],
        'thumbnail_sizes' => [],
    ],
    'mail_template' => [
        'name' => 'Mail Template Media',
        'child_count' => 0,
        'use_parent_configuration' => 0,
        'configuration' => [
            'create_thumbnails' => 1,
            'thumbnail_quality' => 80,
            'keep_aspect_ratio' => 1,
            'private' => 0,
        ],
        'thumbnail_sizes' => [],
    ],
    'product' => [
        'name' => 'Product Media',
        'child_count' => 0,
        'use_parent_configuration' => 0,
        'configuration' => [
            'create_thumbnails' => 1,
            'thumbnail_quality' => 80,
            'keep_aspect_ratio' => 1,
            'private' => 0,
        ],
        'thumbnail_sizes' => [
            [
                280,
                280,
            ],
            [
                400,
                400,
            ],
            [
                800,
                800,
            ],
            [
                1920,
                1920,
            ],
        ],
    ],
    'product_manufacturer' => [
        'name' => 'Product Manufacturer Media',
        'child_count' => 0,
        'use_parent_configuration' => 0,
        'configuration' => [
            'create_thumbnails' => 1,
            'thumbnail_quality' => 80,
            'keep_aspect_ratio' => 1,
            'private' => 0,
        ],
        'thumbnail_sizes' => [
            [
                200,
                200,
            ],
            [
                360,
                360,
            ],
            [
                1920,
                1920,
            ],
        ],
    ],
    'user' => [
        'name' => 'User Media',
        'child_count' => 0,
        'use_parent_configuration' => 0,
        'configuration' => [
            'create_thumbnails' => 1,
            'thumbnail_quality' => 80,
            'keep_aspect_ratio' => 1,
            'private' => 0,
        ],
        'thumbnail_sizes' => [],
    ],
    'import_export_profile' => [
        'name' => 'Imported Media',
        'child_count' => 0,
        'use_parent_configuration' => 1,
        'configuration' => [
            'create_thumbnails' => 1,
            'thumbnail_quality' => 80,
            'keep_aspect_ratio' => 1,
            'private' => 0,
        ],
        'thumbnail_sizes' => [
            [
                400,
                400,
            ],
            [
                800,
                800,
            ],
            [
                1920,
                1920,
            ],
        ],
    ],
    'payment_method' => [
        'name' => 'Payment Method Media',
        'child_count' => 0,
        'use_parent_configuration' => 1,
        'configuration' => [
            'create_thumbnails' => 1,
            'thumbnail_quality' => 80,
            'keep_aspect_ratio' => 1,
            'private' => 0,
        ],
        'thumbnail_sizes' => [],
    ],
    'shipping_method' => [
        'name' => 'Shipping Method Media',
        'child_count' => 0,
        'use_parent_configuration' => 1,
        'configuration' => [
            'create_thumbnails' => 1,
            'thumbnail_quality' => 80,
            'keep_aspect_ratio' => 1,
            'private' => 0,
        ],
        'thumbnail_sizes' => [],
    ],
    'product_document' => [
        'name' => 'Product Document Media',
        'child_count' => 0,
        'use_parent_configuration' => 0,
        'configuration' => [
            'create_thumbnails' => 0,
            'thumbnail_quality' => 80,
            'keep_aspect_ratio' => 1,
            'private' => 0,
        ],
        'thumbnail_sizes' => [],
    ],
];
