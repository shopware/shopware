<?php declare(strict_types=1);

/**
 * The currencies indexed by their ISO code.
 */
return [
    'EUR' => [
        'factor' => 1,
        'symbol' => '€',
        'position' => 1,
        'item_rounding' => [
            'decimals' => '2',
            'interval' => 0.01,
            'roundForNet' => true,
        ],
        'total_rounding' => [
            'decimals' => '2',
            'interval' => 0.01,
            'roundForNet' => true,
        ],
        'tax_free_from' => 0,
        'translations' => [
            'en-GB' => [
                'short_name' => 'EUR',
                'name' => 'Euro',
            ],
            'de-DE' => [
                'short_name' => 'EUR',
                'name' => 'Euro',
            ],
        ],
    ],
    'CHF' => [
        'factor' => 1.1,
        'symbol' => 'Fr',
        'position' => 1,
        'item_rounding' => [
            'decimals' => '2',
            'interval' => 0.01,
            'roundForNet' => true,
        ],
        'total_rounding' => [
            'decimals' => '2',
            'interval' => 0.01,
            'roundForNet' => true,
        ],
        'tax_free_from' => 0,
        'translations' => [
            'en-GB' => [
                'short_name' => 'CHF',
                'name' => 'Swiss francs',
            ],
            'de-DE' => [
                'short_name' => 'CHF',
                'name' => 'Schweizer Franken',
            ],
        ],
    ],
    'CZK' => [
        'factor' => 26.735,
        'symbol' => 'Kč',
        'position' => 1,
        'item_rounding' => [
            'decimals' => '2',
            'interval' => 0.01,
            'roundForNet' => true,
        ],
        'total_rounding' => [
            'decimals' => '2',
            'interval' => 0.01,
            'roundForNet' => true,
        ],
        'tax_free_from' => 0,
        'translations' => [
            'en-GB' => [
                'short_name' => 'CZK',
                'name' => 'Czech koruna',
            ],
            'de-DE' => [
                'short_name' => 'CZK',
                'name' => 'Tschechische Krone',
            ],
        ],
    ],
    'DKK' => [
        'factor' => 7.47,
        'symbol' => 'kr',
        'position' => 1,
        'item_rounding' => [
            'decimals' => '2',
            'interval' => 0.01,
            'roundForNet' => true,
        ],
        'total_rounding' => [
            'decimals' => '2',
            'interval' => 0.01,
            'roundForNet' => true,
        ],
        'tax_free_from' => 0,
        'translations' => [
            'en-GB' => [
                'short_name' => 'DKK',
                'name' => 'Danish krone',
            ],
            'de-DE' => [
                'short_name' => 'DKK',
                'name' => 'Dänische Kronen',
            ],
        ],
    ],
    'GBP' => [
        'factor' => 0.89157,
        'symbol' => '£',
        'position' => 1,
        'item_rounding' => [
            'decimals' => '2',
            'interval' => 0.01,
            'roundForNet' => true,
        ],
        'total_rounding' => [
            'decimals' => '2',
            'interval' => 0.01,
            'roundForNet' => true,
        ],
        'tax_free_from' => 0,
        'translations' => [
            'en-GB' => [
                'short_name' => 'GBP',
                'name' => 'Pound',
            ],
            'de-DE' => [
                'short_name' => 'GBP',
                'name' => 'Pfund',
            ],
        ],
    ],
    'NOK' => [
        'factor' => 0.099,
        'symbol' => 'nkr',
        'position' => 1,
        'item_rounding' => [
            'decimals' => '2',
            'interval' => 0.01,
            'roundForNet' => true,
        ],
        'total_rounding' => [
            'decimals' => '2',
            'interval' => 0.01,
            'roundForNet' => true,
        ],
        'tax_free_from' => 0,
        'translations' => [
            'en-GB' => [
                'short_name' => 'NOK',
                'name' => 'Norwegian krone',
            ],
            'de-DE' => [
                'short_name' => 'NOK',
                'name' => 'Norwegische Kronen',
            ],
        ],
    ],
    'PLN' => [
        'factor' => 4.33,
        'symbol' => 'zł',
        'position' => 1,
        'item_rounding' => [
            'decimals' => '2',
            'interval' => 0.01,
            'roundForNet' => true,
        ],
        'total_rounding' => [
            'decimals' => '2',
            'interval' => 0.01,
            'roundForNet' => true,
        ],
        'tax_free_from' => 0,
        'translations' => [
            'en-GB' => [
                'short_name' => 'PLN',
                'name' => 'Złoty',
            ],
            'de-DE' => [
                'short_name' => 'PLN',
                'name' => 'Złoty',
            ],
        ],
    ],
    'SEK' => [
        'factor' => 10.51,
        'symbol' => 'kr',
        'position' => 1,
        'item_rounding' => [
            'decimals' => '2',
            'interval' => 0.01,
            'roundForNet' => true,
        ],
        'total_rounding' => [
            'decimals' => '2',
            'interval' => 0.01,
            'roundForNet' => true,
        ],
        'tax_free_from' => 0,
        'translations' => [
            'en-GB' => [
                // set by a migration that corrected this translation
                'updated_at' => true,
                'short_name' => 'SEK',
                'name' => 'Swedish krona',
            ],
            'de-DE' => [
                'short_name' => 'SEK',
                'name' => 'Schwedische Kronen',
            ],
        ],
    ],
    'USD' => [
        'factor' => 1.17085,
        'symbol' => '$',
        'position' => 1,
        'item_rounding' => [
            'decimals' => '2',
            'interval' => 0.01,
            'roundForNet' => true,
        ],
        'total_rounding' => [
            'decimals' => '2',
            'interval' => 0.01,
            'roundForNet' => true,
        ],
        'tax_free_from' => 0,
        'translations' => [
            'en-GB' => [
                'short_name' => 'USD',
                'name' => 'US-Dollar',
            ],
            'de-DE' => [
                'short_name' => 'USD',
                'name' => 'US-Dollar',
            ],
        ],
    ],
];
