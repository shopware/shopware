<?php declare(strict_types=1);

/**
 * The number range types indexed by their technical name, each with its default number range.
 */
return [
    'document_invoice' => [
        'global' => 0,
        'translations' => [
            'en-GB' => [
                'type_name' => 'Invoice',
            ],
            'de-DE' => [
                'type_name' => 'Rechnung',
            ],
        ],
        'number_range' => [
            'global' => 1,
            'pattern' => '{n}',
            'start' => 1000,
            'translations' => [
                'en-GB' => [
                    'name' => 'Invoices',
                ],
                'de-DE' => [
                    'name' => 'Rechnungen',
                ],
            ],
        ],
    ],
    'document_storno' => [
        'global' => 0,
        'translations' => [
            'en-GB' => [
                'type_name' => 'Cancellation',
            ],
            'de-DE' => [
                'type_name' => 'Storno',
            ],
        ],
        'number_range' => [
            'global' => 1,
            'pattern' => '{n}',
            'start' => 1000,
            'translations' => [
                'en-GB' => [
                    'name' => 'Cancellations',
                ],
                'de-DE' => [
                    'name' => 'Stornos',
                ],
            ],
        ],
    ],
    'document_delivery_note' => [
        'global' => 0,
        'translations' => [
            'en-GB' => [
                'type_name' => 'Delivery note',
            ],
            'de-DE' => [
                'type_name' => 'Lieferschein',
            ],
        ],
        'number_range' => [
            'global' => 1,
            'pattern' => '{n}',
            'start' => 1000,
            'translations' => [
                'en-GB' => [
                    'name' => 'Delivery notes',
                ],
                'de-DE' => [
                    'name' => 'Lieferscheine',
                ],
            ],
        ],
    ],
    'document_credit_note' => [
        'global' => 0,
        'translations' => [
            'en-GB' => [
                'type_name' => 'Credit note',
            ],
            'de-DE' => [
                'type_name' => 'Gutschrift',
            ],
        ],
        'number_range' => [
            'global' => 1,
            'pattern' => '{n}',
            'start' => 1000,
            'translations' => [
                'en-GB' => [
                    'name' => 'Credit notes',
                ],
                'de-DE' => [
                    'name' => 'Gutschriften',
                ],
            ],
        ],
    ],
    'product' => [
        'global' => 1,
        'translations' => [
            'en-GB' => [
                'type_name' => 'Product',
            ],
            'de-DE' => [
                'type_name' => 'Produkt',
            ],
        ],
        'number_range' => [
            'global' => 1,
            'pattern' => 'SW{n}',
            'start' => 10000,
            'translations' => [
                'en-GB' => [
                    'name' => 'Products',
                ],
                'de-DE' => [
                    'name' => 'Produkte',
                ],
            ],
        ],
    ],
    'order' => [
        'global' => 0,
        'translations' => [
            'en-GB' => [
                'type_name' => 'Order',
            ],
            'de-DE' => [
                'type_name' => 'Bestellung',
            ],
        ],
        'number_range' => [
            'global' => 1,
            'pattern' => '{n}',
            'start' => 10000,
            'translations' => [
                'en-GB' => [
                    'name' => 'Orders',
                ],
                'de-DE' => [
                    'name' => 'Bestellungen',
                ],
            ],
        ],
    ],
    'customer' => [
        'global' => 0,
        'translations' => [
            'en-GB' => [
                'type_name' => 'Customer',
            ],
            'de-DE' => [
                'type_name' => 'Kunde',
            ],
        ],
        'number_range' => [
            'global' => 1,
            'pattern' => '{n}',
            'start' => 10000,
            'translations' => [
                'en-GB' => [
                    'name' => 'Customers',
                ],
                'de-DE' => [
                    'name' => 'Kunden',
                ],
            ],
        ],
    ],
];
