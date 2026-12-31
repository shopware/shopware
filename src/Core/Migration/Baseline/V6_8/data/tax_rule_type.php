<?php declare(strict_types=1);

/**
 * The types of tax rules indexed by their technical name.
 */
return [
    'zip_code' => [
        'position' => 0,
        'translations' => [
            'en-GB' => [
                'type_name' => 'Zip Code',
            ],
            'de-DE' => [
                'type_name' => 'Postleitzahl',
            ],
        ],
    ],
    'zip_code_range' => [
        'position' => 1,
        'translations' => [
            'en-GB' => [
                'type_name' => 'Zip Code Range',
            ],
            'de-DE' => [
                'type_name' => 'Postleitzahl Bereich',
            ],
        ],
    ],
    'individual_states' => [
        'position' => 2,
        'translations' => [
            'en-GB' => [
                'type_name' => 'Individual States',
            ],
            'de-DE' => [
                'type_name' => 'Individuelle Bundesländer',
            ],
        ],
    ],
    'entire_country' => [
        'position' => 3,
        'translations' => [
            'en-GB' => [
                'type_name' => 'Entire Country',
            ],
            'de-DE' => [
                'type_name' => 'Gesamte Land',
            ],
        ],
    ],
];
