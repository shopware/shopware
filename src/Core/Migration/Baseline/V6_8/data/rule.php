<?php declare(strict_types=1);

/**
 * The rules indexed by their name, with their tree of conditions.
 */
return [
    'Cart >= 0' => [
        'priority' => 100,
        'invalid' => 0,
        'conditions' => [
            [
                'type' => 'orContainer',
                'position' => 0,
                'children' => [
                    [
                        'type' => 'andContainer',
                        'position' => 0,
                        'children' => [
                            [
                                'type' => 'cartCartAmount',
                                'value' => [
                                    'amount' => 0,
                                    'operator' => '>=',
                                ],
                                'position' => 0,
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
    'Always valid (Default)' => [
        'priority' => 100,
        'invalid' => 0,
        'conditions' => [
            [
                'type' => 'orContainer',
                'position' => 0,
                'children' => [
                    [
                        'type' => 'andContainer',
                        'position' => 0,
                        'children' => [
                            [
                                'type' => 'alwaysValid',
                                'position' => 0,
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
    'Shopping cart / Order with digital products' => [
        'priority' => 1,
        'invalid' => 0,
        'conditions' => [
            [
                'type' => 'andContainer',
                'value' => [],
                'position' => 0,
                'children' => [
                    [
                        'type' => 'cartLineItemProductType',
                        'value' => [
                            'operator' => '=',
                            'productType' => 'digital',
                        ],
                        'position' => 0,
                    ],
                ],
            ],
        ],
    ],
];
