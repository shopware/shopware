<?php declare(strict_types=1);

/**
 * The shipping methods indexed by their technical name.
 */
return [
    'shipping_standard' => [
        'active' => 1,
        'position' => 1,
        'tax_type' => 'auto',
        'availability_rule' => 'Cart >= 0',
        'delivery_time' => '1-3-day',
        'translations' => [
            'en-GB' => [
                'name' => 'Standard',
            ],
            'de-DE' => [
                'name' => 'Standard',
            ],
        ],
        'prices' => [
            [
                'calculation' => 1,
                'currency_price' => [
                    'cb7d2554b0ce847cd82f3ac9bd1c0dfca' => [
                        'net' => '0',
                        'gross' => '0',
                        'linked' => false,
                        'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
                    ],
                ],
                'quantity_start' => 0,
            ],
        ],
    ],
    'shipping_express' => [
        'active' => 1,
        'position' => 1,
        'tax_type' => 'auto',
        'availability_rule' => 'Cart >= 0',
        'delivery_time' => '1-3-day',
        'translations' => [
            'en-GB' => [
                'name' => 'Express',
            ],
            'de-DE' => [
                'name' => 'Express',
            ],
        ],
        'prices' => [
            [
                'calculation' => 1,
                'currency_price' => [
                    'cb7d2554b0ce847cd82f3ac9bd1c0dfca' => [
                        'net' => '0',
                        'gross' => '0',
                        'linked' => false,
                        'currencyId' => 'b7d2554b0ce847cd82f3ac9bd1c0dfca',
                    ],
                ],
                'quantity_start' => 0,
            ],
        ],
    ],
];
