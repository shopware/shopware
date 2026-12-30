<?php declare(strict_types=1);

/**
 * The product sortings of the listing indexed by their url key.
 */
return [
    'name-asc' => [
        'priority' => 4,
        'active' => 1,
        'fields' => [
            [
                'field' => 'product.name',
                'order' => 'asc',
                'priority' => 1,
                'naturalSorting' => 0,
            ],
        ],
        'locked' => 0,
        'translations' => [
            'en-GB' => [
                'label' => 'Name A-Z',
            ],
            'de-DE' => [
                'label' => 'Name A-Z',
            ],
        ],
    ],
    'name-desc' => [
        'priority' => 3,
        'active' => 1,
        'fields' => [
            [
                'field' => 'product.name',
                'order' => 'desc',
                'priority' => 1,
                'naturalSorting' => 0,
            ],
        ],
        'locked' => 0,
        'translations' => [
            'en-GB' => [
                'label' => 'Name Z-A',
            ],
            'de-DE' => [
                'label' => 'Name Z-A',
            ],
        ],
    ],
    'price-asc' => [
        'priority' => 2,
        'active' => 1,
        'fields' => [
            [
                'field' => 'product.cheapestPrice',
                'order' => 'asc',
                'priority' => 1,
                'naturalSorting' => 0,
            ],
        ],
        'locked' => 0,
        'translations' => [
            'en-GB' => [
                'label' => 'Price ascending',
            ],
            'de-DE' => [
                'label' => 'Preis aufsteigend',
            ],
        ],
    ],
    'price-desc' => [
        'priority' => 1,
        'active' => 1,
        'fields' => [
            [
                'field' => 'product.cheapestPrice',
                'order' => 'desc',
                'priority' => 1,
                'naturalSorting' => 0,
            ],
        ],
        'locked' => 0,
        'translations' => [
            'en-GB' => [
                'label' => 'Price descending',
            ],
            'de-DE' => [
                'label' => 'Preis absteigend',
            ],
        ],
    ],
    'score' => [
        'priority' => 0,
        'active' => 1,
        'fields' => [
            [
                'field' => '_score',
                'order' => 'desc',
                'priority' => 1,
                'naturalSorting' => 0,
            ],
        ],
        'locked' => 1,
        'translations' => [
            'en-GB' => [
                'label' => 'Top results',
            ],
            'de-DE' => [
                'label' => 'Beste Ergebnisse',
            ],
        ],
    ],
    'topseller' => [
        'priority' => 0,
        'active' => 1,
        'fields' => [
            [
                'field' => 'product.sales',
                'order' => 'desc',
                'priority' => 1,
                'naturalSorting' => 0,
            ],
        ],
        'locked' => 0,
        'translations' => [
            'en-GB' => [
                'label' => 'Topseller',
            ],
            'de-DE' => [
                'label' => 'Topseller',
            ],
        ],
    ],
];
