<?php declare(strict_types=1);

/**
 * The measurement systems indexed by their technical name, with their display units indexed by short name.
 */
return [
    'metric' => [
        'translations' => [
            'en-GB' => [
                'name' => 'Metric system',
            ],
            'de-DE' => [
                'name' => 'Metrisches System',
            ],
        ],
        'units' => [
            'm' => [
                'default' => 0,
                'type' => 'length',
                'factor' => 1000,
                'precision' => 2,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Meter',
                    ],
                    'de-DE' => [
                        'name' => 'Meter',
                    ],
                ],
            ],
            'cm' => [
                'default' => 0,
                'type' => 'length',
                'factor' => 10,
                'precision' => 2,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Centimeter',
                    ],
                    'de-DE' => [
                        'name' => 'Zentimeter',
                    ],
                ],
            ],
            'mm' => [
                'default' => 1,
                'type' => 'length',
                'factor' => 1,
                'precision' => 3,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Millimeter',
                    ],
                    'de-DE' => [
                        'name' => 'Millimeter',
                    ],
                ],
            ],
            'kg' => [
                'default' => 1,
                'type' => 'weight',
                'factor' => 1,
                'precision' => 6,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Kilogram',
                    ],
                    'de-DE' => [
                        'name' => 'Kilogramm',
                    ],
                ],
            ],
            'g' => [
                'default' => 0,
                'type' => 'weight',
                'factor' => 0.001,
                'precision' => 2,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Gram',
                    ],
                    'de-DE' => [
                        'name' => 'Gramm',
                    ],
                ],
            ],
        ],
    ],
    'imperial' => [
        'translations' => [
            'en-GB' => [
                'name' => 'Imperial system',
            ],
            'de-DE' => [
                'name' => 'Angloamerikanisches Maßsystem',
            ],
        ],
        'units' => [
            'in' => [
                'default' => 1,
                'type' => 'length',
                'factor' => 25.4,
                'precision' => 2,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Inch',
                    ],
                    'de-DE' => [
                        'name' => 'Zoll',
                    ],
                ],
            ],
            'ft' => [
                'default' => 0,
                'type' => 'length',
                'factor' => 304.8,
                'precision' => 2,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Foot',
                    ],
                    'de-DE' => [
                        'name' => 'Fuß',
                    ],
                ],
            ],
            'yd' => [
                'default' => 0,
                'type' => 'length',
                'factor' => 914.4,
                'precision' => 2,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Yard',
                    ],
                    'de-DE' => [
                        'name' => 'Yard',
                    ],
                ],
            ],
            'lb' => [
                'default' => 1,
                'type' => 'weight',
                'factor' => 0.453592,
                'precision' => 2,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Pound',
                    ],
                    'de-DE' => [
                        'name' => 'Pfund',
                    ],
                ],
            ],
            'oz' => [
                'default' => 0,
                'type' => 'weight',
                'factor' => 0.0283495,
                'precision' => 2,
                'translations' => [
                    'en-GB' => [
                        'name' => 'Ounce',
                    ],
                    'de-DE' => [
                        'name' => 'Unze',
                    ],
                ],
            ],
        ],
    ],
];
