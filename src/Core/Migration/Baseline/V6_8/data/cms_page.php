<?php declare(strict_types=1);

/**
 * The default layouts of the shopping experiences with their sections, blocks and slots.
 */
return [
    [
        'type' => 'product_list',
        'locked' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Default listing layout',
            ],
            'de-DE' => [
                'name' => 'Standard Kategorie-Layout',
            ],
        ],
        'sections' => [
            [
                'position' => 0,
                'type' => 'default',
                'locked' => 0,
                'sizing_mode' => 'boxed',
                'mobile_behavior' => 'wrap',
                'blocks' => [
                    [
                        'position' => 0,
                        'section_position' => 'main',
                        'type' => 'category-heading',
                        'name' => 'Category name',
                        'locked' => 1,
                        'slots' => [
                            [
                                'type' => 'category-name',
                                'slot' => 'content',
                                'locked' => 1,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'content' => [
                                                'value' => 'category.name',
                                                'source' => 'mapped',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    [
                        'position' => 1,
                        'section_position' => 'main',
                        'type' => 'image-text',
                        'name' => 'Category info',
                        'locked' => 1,
                        'margin_top' => '20px',
                        'margin_bottom' => '20px',
                        'background_media_mode' => 'cover',
                        'slots' => [
                            [
                                'type' => 'image',
                                'slot' => 'left',
                                'locked' => 1,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'url' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                            'media' => [
                                                'value' => 'category.media',
                                                'source' => 'mapped',
                                            ],
                                            'newTab' => [
                                                'value' => false,
                                                'source' => 'static',
                                            ],
                                            'minHeight' => [
                                                'value' => '320px',
                                                'source' => 'static',
                                            ],
                                            'displayMode' => [
                                                'value' => 'cover',
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                    'de-DE' => [
                                        'config' => [
                                            'url' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                            'media' => [
                                                'value' => 'category.media',
                                                'source' => 'mapped',
                                            ],
                                            'newTab' => [
                                                'value' => false,
                                                'source' => 'static',
                                            ],
                                            'minHeight' => [
                                                'value' => '320px',
                                                'source' => 'static',
                                            ],
                                            'displayMode' => [
                                                'value' => 'cover',
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                            [
                                'type' => 'text',
                                'slot' => 'right',
                                'locked' => 1,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'content' => [
                                                'value' => 'category.description',
                                                'source' => 'mapped',
                                            ],
                                        ],
                                    ],
                                    'de-DE' => [
                                        'config' => [
                                            'content' => [
                                                'value' => 'category.description',
                                                'source' => 'mapped',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    [
                        'position' => 2,
                        'section_position' => 'main',
                        'type' => 'sidebar-filter',
                        'name' => 'Filter',
                        'locked' => 1,
                        'slots' => [
                            [
                                'type' => 'sidebar-filter',
                                'slot' => 'content',
                                'locked' => 1,
                                'translations' => [
                                    'en-GB' => [],
                                ],
                            ],
                        ],
                    ],
                    [
                        'position' => 3,
                        'section_position' => 'main',
                        'type' => 'product-listing',
                        'name' => 'Category listing',
                        'locked' => 1,
                        'margin_top' => '20px',
                        'margin_bottom' => '20px',
                        'background_media_mode' => 'cover',
                        'slots' => [
                            [
                                'type' => 'product-listing',
                                'slot' => 'content',
                                'locked' => 1,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'boxLayout' => [
                                                'value' => 'standard',
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                    'de-DE' => [
                                        'config' => [
                                            'boxLayout' => [
                                                'value' => 'standard',
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
    [
        'type' => 'product_list',
        'locked' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Default listing layout with sidebar',
            ],
            'de-DE' => [
                'name' => 'Standard Kategorie-Layout mit Sidebar',
            ],
        ],
        'sections' => [
            [
                'position' => 0,
                'type' => 'default',
                'locked' => 0,
                'sizing_mode' => 'boxed',
                'mobile_behavior' => 'wrap',
                'blocks' => [
                    [
                        'position' => 0,
                        'section_position' => 'main',
                        'type' => 'category-heading',
                        'name' => 'Category name',
                        'locked' => 1,
                        'slots' => [
                            [
                                'type' => 'category-name',
                                'slot' => 'content',
                                'locked' => 1,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'content' => [
                                                'value' => 'category.name',
                                                'source' => 'mapped',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    [
                        'position' => 1,
                        'section_position' => 'main',
                        'type' => 'image-text',
                        'name' => 'Category info',
                        'locked' => 1,
                        'margin_top' => '20px',
                        'margin_bottom' => '20px',
                        'background_media_mode' => 'cover',
                        'slots' => [
                            [
                                'type' => 'image',
                                'slot' => 'left',
                                'locked' => 1,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'url' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                            'media' => [
                                                'value' => 'category.media',
                                                'source' => 'mapped',
                                            ],
                                            'newTab' => [
                                                'value' => false,
                                                'source' => 'static',
                                            ],
                                            'minHeight' => [
                                                'value' => '320px',
                                                'source' => 'static',
                                            ],
                                            'displayMode' => [
                                                'value' => 'cover',
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                    'de-DE' => [
                                        'config' => [
                                            'url' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                            'media' => [
                                                'value' => 'category.media',
                                                'source' => 'mapped',
                                            ],
                                            'newTab' => [
                                                'value' => false,
                                                'source' => 'static',
                                            ],
                                            'minHeight' => [
                                                'value' => '320px',
                                                'source' => 'static',
                                            ],
                                            'displayMode' => [
                                                'value' => 'cover',
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                            [
                                'type' => 'text',
                                'slot' => 'right',
                                'locked' => 1,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'content' => [
                                                'value' => 'category.description',
                                                'source' => 'mapped',
                                            ],
                                        ],
                                    ],
                                    'de-DE' => [
                                        'config' => [
                                            'content' => [
                                                'value' => 'category.description',
                                                'source' => 'mapped',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            [
                'position' => 1,
                'type' => 'sidebar',
                'locked' => 0,
                'sizing_mode' => 'boxed',
                'mobile_behavior' => 'wrap',
                'blocks' => [
                    [
                        'position' => 1,
                        'section_position' => 'sidebar',
                        'type' => 'category-navigation',
                        'name' => 'Sidebar navigation',
                        'locked' => 1,
                        'margin_bottom' => '30px',
                        'background_media_mode' => 'cover',
                        'slots' => [
                            [
                                'type' => 'category-navigation',
                                'slot' => 'content',
                                'locked' => 1,
                                'translations' => [
                                    'en-GB' => [],
                                    'de-DE' => [],
                                ],
                            ],
                        ],
                    ],
                    [
                        'position' => 2,
                        'section_position' => 'sidebar',
                        'type' => 'sidebar-filter',
                        'name' => 'Sidebar filter',
                        'locked' => 1,
                        'background_media_mode' => 'cover',
                        'slots' => [
                            [
                                'type' => 'sidebar-filter',
                                'slot' => 'content',
                                'locked' => 1,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'boxLayout' => [
                                                'value' => 'standard',
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                    'de-DE' => [
                                        'config' => [
                                            'boxLayout' => [
                                                'value' => 'standard',
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                            [
                                'type' => 'sidebar-filter',
                                'slot' => 'content',
                                'locked' => 1,
                                'translations' => [],
                            ],
                        ],
                    ],
                    [
                        'position' => 2,
                        'section_position' => 'main',
                        'type' => 'product-listing',
                        'name' => 'Category listing',
                        'locked' => 1,
                        'margin_top' => '20px',
                        'margin_bottom' => '20px',
                        'background_media_mode' => 'cover',
                        'slots' => [
                            [
                                'type' => 'product-listing',
                                'slot' => 'content',
                                'locked' => 1,
                                'translations' => [],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
    [
        'type' => 'page',
        'locked' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Default shop page layout with contact form',
            ],
            'de-DE' => [
                'name' => 'Standard Shopseiten-Layout mit Kontaktformular',
            ],
        ],
        'sections' => [
            [
                'position' => 0,
                'type' => 'default',
                'locked' => 0,
                'sizing_mode' => 'boxed',
                'mobile_behavior' => 'wrap',
                'blocks' => [
                    [
                        'position' => 1,
                        'section_position' => 'main',
                        'type' => 'form',
                        'name' => 'Contact form',
                        'locked' => 1,
                        'margin_top' => '20px',
                        'margin_bottom' => '20px',
                        'background_media_mode' => 'cover',
                        'slots' => [
                            [
                                'type' => 'form',
                                'slot' => 'content',
                                'locked' => 1,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'type' => [
                                                'value' => 'contact',
                                                'source' => 'static',
                                            ],
                                            'mailReceiver' => [
                                                'value' => [],
                                                'source' => 'static',
                                            ],
                                            'confirmationText' => [
                                                'value' => '',
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                    'de-DE' => [
                                        'config' => [
                                            'type' => [
                                                'value' => 'contact',
                                                'source' => 'static',
                                            ],
                                            'mailReceiver' => [
                                                'value' => [],
                                                'source' => 'static',
                                            ],
                                            'confirmationText' => [
                                                'value' => '',
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
    [
        'type' => 'page',
        'locked' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Default shop page layout with newsletter form',
            ],
            'de-DE' => [
                'name' => 'Standard Shopseiten-Layout mit Newsletterformular',
            ],
        ],
        'sections' => [
            [
                'position' => 0,
                'type' => 'default',
                'locked' => 0,
                'sizing_mode' => 'boxed',
                'mobile_behavior' => 'wrap',
                'blocks' => [
                    [
                        'position' => 1,
                        'section_position' => 'main',
                        'type' => 'form',
                        'name' => 'Newsletter form',
                        'locked' => 1,
                        'margin_top' => '20px',
                        'margin_bottom' => '20px',
                        'background_media_mode' => 'cover',
                        'slots' => [
                            [
                                'type' => 'form',
                                'slot' => 'content',
                                'locked' => 1,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'type' => [
                                                'value' => 'newsletter',
                                                'source' => 'static',
                                            ],
                                            'mailReceiver' => [
                                                'value' => [],
                                                'source' => 'static',
                                            ],
                                            'confirmationText' => [
                                                'value' => '',
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                    'de-DE' => [
                                        'config' => [
                                            'type' => [
                                                'value' => 'newsletter',
                                                'source' => 'static',
                                            ],
                                            'mailReceiver' => [
                                                'value' => [],
                                                'source' => 'static',
                                            ],
                                            'confirmationText' => [
                                                'value' => '',
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
    [
        'type' => 'page',
        'locked' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Payment / Shipping',
            ],
            'de-DE' => [
                'name' => 'Versand und Zahlung',
            ],
        ],
        'sections' => [
            [
                'position' => 0,
                'type' => 'default',
                'locked' => 0,
                'sizing_mode' => 'boxed',
                'mobile_behavior' => 'wrap',
                'blocks' => [
                    [
                        'position' => 0,
                        'section_position' => 'main',
                        'type' => 'text',
                        'locked' => 0,
                        'margin_top' => '20px',
                        'margin_bottom' => '20px',
                        'margin_left' => '20px',
                        'margin_right' => '20px',
                        'background_media_mode' => 'cover',
                        'slots' => [
                            [
                                'type' => 'text',
                                'slot' => 'content',
                                'locked' => 0,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'content' => [
                                                'value' => '<h2>Payment / Shipping</h2><hr><p>Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet. Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet.</p>',
                                                'source' => 'static',
                                            ],
                                            'verticalAlign' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                    'de-DE' => [
                                        'config' => [
                                            'content' => [
                                                'value' => '<h2>Versand und Zahlung</h2><hr><p>Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet. Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet.</p>',
                                                'source' => 'static',
                                            ],
                                            'verticalAlign' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
    [
        'type' => 'page',
        'locked' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Terms of service',
            ],
            'de-DE' => [
                'name' => 'AGB',
            ],
        ],
        'sections' => [
            [
                'position' => 0,
                'type' => 'default',
                'locked' => 0,
                'sizing_mode' => 'boxed',
                'mobile_behavior' => 'wrap',
                'blocks' => [
                    [
                        'position' => 0,
                        'section_position' => 'main',
                        'type' => 'text',
                        'locked' => 0,
                        'margin_top' => '20px',
                        'margin_bottom' => '20px',
                        'margin_left' => '20px',
                        'margin_right' => '20px',
                        'background_media_mode' => 'cover',
                        'slots' => [
                            [
                                'type' => 'text',
                                'slot' => 'content',
                                'locked' => 0,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'content' => [
                                                'value' => '<h2>Terms of service</h2><hr><p>Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet. Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet.</p>',
                                                'source' => 'static',
                                            ],
                                            'verticalAlign' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                    'de-DE' => [
                                        'config' => [
                                            'content' => [
                                                'value' => '<h2>AGB</h2><hr><p>Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet. Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet.</p>',
                                                'source' => 'static',
                                            ],
                                            'verticalAlign' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
    [
        'type' => 'page',
        'locked' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Right of rescission',
            ],
            'de-DE' => [
                'name' => 'Widerrufsbelehrungen',
            ],
        ],
        'sections' => [
            [
                'position' => 0,
                'type' => 'default',
                'locked' => 0,
                'sizing_mode' => 'boxed',
                'mobile_behavior' => 'wrap',
                'blocks' => [
                    [
                        'position' => 0,
                        'section_position' => 'main',
                        'type' => 'text',
                        'locked' => 0,
                        'margin_top' => '20px',
                        'margin_bottom' => '20px',
                        'margin_left' => '20px',
                        'margin_right' => '20px',
                        'background_media_mode' => 'cover',
                        'slots' => [
                            [
                                'type' => 'text',
                                'slot' => 'content',
                                'locked' => 0,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'content' => [
                                                'value' => '<h2>Right of rescission</h2><hr><p>Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet. Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet.</p>',
                                                'source' => 'static',
                                            ],
                                            'verticalAlign' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                    'de-DE' => [
                                        'config' => [
                                            'content' => [
                                                'value' => '<h2>Widerrufsbelehrungen</h2><hr><p>Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet. Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet.</p>',
                                                'source' => 'static',
                                            ],
                                            'verticalAlign' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
    [
        'type' => 'page',
        'locked' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Privacy',
            ],
            'de-DE' => [
                'name' => 'Datenschutz',
            ],
        ],
        'sections' => [
            [
                'position' => 0,
                'type' => 'default',
                'locked' => 0,
                'sizing_mode' => 'boxed',
                'mobile_behavior' => 'wrap',
                'blocks' => [
                    [
                        'position' => 0,
                        'section_position' => 'main',
                        'type' => 'text',
                        'locked' => 0,
                        'margin_top' => '20px',
                        'margin_bottom' => '20px',
                        'margin_left' => '20px',
                        'margin_right' => '20px',
                        'background_media_mode' => 'cover',
                        'slots' => [
                            [
                                'type' => 'text',
                                'slot' => 'content',
                                'locked' => 0,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'content' => [
                                                'value' => '<h2>Privacy</h2><hr><p>Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet. Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet.</p>',
                                                'source' => 'static',
                                            ],
                                            'verticalAlign' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                    'de-DE' => [
                                        'config' => [
                                            'content' => [
                                                'value' => '<h2>Datenschutz</h2><hr><p>Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet. Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet.</p>',
                                                'source' => 'static',
                                            ],
                                            'verticalAlign' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
    [
        'type' => 'page',
        'locked' => 0,
        'translations' => [
            'en-GB' => [
                'name' => 'Imprint',
            ],
            'de-DE' => [
                'name' => 'Impressum',
            ],
        ],
        'sections' => [
            [
                'position' => 0,
                'type' => 'default',
                'locked' => 0,
                'sizing_mode' => 'boxed',
                'mobile_behavior' => 'wrap',
                'blocks' => [
                    [
                        'position' => 0,
                        'section_position' => 'main',
                        'type' => 'text',
                        'locked' => 0,
                        'margin_top' => '20px',
                        'margin_bottom' => '20px',
                        'margin_left' => '20px',
                        'margin_right' => '20px',
                        'background_media_mode' => 'cover',
                        'slots' => [
                            [
                                'type' => 'text',
                                'slot' => 'content',
                                'locked' => 0,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'content' => [
                                                'value' => '<h2>Imprint</h2><hr><p>Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet. Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet.</p>',
                                                'source' => 'static',
                                            ],
                                            'verticalAlign' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                    'de-DE' => [
                                        'config' => [
                                            'content' => [
                                                'value' => '<h2>Impressum</h2><hr><p>Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet. Lorem ipsum dolor sit amet, consetetur sadipscing elitr, sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat, sed diam voluptua. At vero eos et accusam et justo duo dolores et ea rebum. Stet clita kasd gubergren, no sea takimata sanctus est Lorem ipsum dolor sit amet.</p>',
                                                'source' => 'static',
                                            ],
                                            'verticalAlign' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
    [
        'type' => 'page',
        'locked' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Default shop page layout with revocation request form',
            ],
            'de-DE' => [
                'name' => 'Standard Shopseiten-Layout mit Formular für Widerrufsanträge',
            ],
        ],
        'sections' => [
            [
                'position' => 0,
                'type' => 'default',
                'locked' => 0,
                'sizing_mode' => 'boxed',
                'mobile_behavior' => 'wrap',
                'blocks' => [
                    [
                        'position' => 1,
                        'section_position' => 'main',
                        'type' => 'form',
                        'name' => 'Revocation request form',
                        'locked' => 1,
                        'margin_top' => '20px',
                        'margin_bottom' => '20px',
                        'margin_left' => '20px',
                        'margin_right' => '20px',
                        'background_media_mode' => 'cover',
                        'slots' => [
                            [
                                'type' => 'form',
                                'slot' => 'content',
                                'locked' => 1,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'type' => [
                                                'value' => 'revocationRequest',
                                                'source' => 'static',
                                            ],
                                            'mailReceiver' => [
                                                'value' => [],
                                                'source' => 'static',
                                            ],
                                            'confirmationText' => [
                                                'value' => '',
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                    'de-DE' => [
                                        'config' => [
                                            'type' => [
                                                'value' => 'revocationRequest',
                                                'source' => 'static',
                                            ],
                                            'mailReceiver' => [
                                                'value' => [],
                                                'source' => 'static',
                                            ],
                                            'confirmationText' => [
                                                'value' => '',
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
    [
        'id' => '7a6d253a67204037966f42b0119704d5',
        'type' => 'product_detail',
        'locked' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Default product page Layout',
            ],
            'de-DE' => [
                'name' => 'Standard Produktseite-Layout',
            ],
        ],
        'sections' => [
            [
                'position' => 0,
                'type' => 'default',
                'locked' => 0,
                'sizing_mode' => 'boxed',
                'mobile_behavior' => 'wrap',
                'blocks' => [
                    [
                        'position' => 0,
                        'section_position' => 'main',
                        'type' => 'product-heading',
                        'name' => 'Product heading',
                        'locked' => 1,
                        'margin_top' => '0',
                        'margin_bottom' => '20px',
                        'margin_left' => '0',
                        'margin_right' => '0',
                        'background_media_mode' => 'cover',
                        'slots' => [
                            [
                                'type' => 'product-name',
                                'slot' => 'left',
                                'locked' => 1,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'content' => [
                                                'value' => 'product.name',
                                                'source' => 'mapped',
                                            ],
                                            'verticalAlign' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                    'de-DE' => [
                                        'config' => [
                                            'content' => [
                                                'value' => 'product.name',
                                                'source' => 'mapped',
                                            ],
                                            'verticalAlign' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                            [
                                'type' => 'manufacturer-logo',
                                'slot' => 'right',
                                'locked' => 1,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'url' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                            'media' => [
                                                'value' => 'product.manufacturer.media',
                                                'source' => 'mapped',
                                            ],
                                            'newTab' => [
                                                'value' => true,
                                                'source' => 'static',
                                            ],
                                            'minHeight' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                            'displayMode' => [
                                                'value' => 'standard',
                                                'source' => 'static',
                                            ],
                                            'verticalAlign' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                    'de-DE' => [
                                        'config' => [
                                            'url' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                            'media' => [
                                                'value' => 'product.manufacturer.media',
                                                'source' => 'mapped',
                                            ],
                                            'newTab' => [
                                                'value' => true,
                                                'source' => 'static',
                                            ],
                                            'minHeight' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                            'displayMode' => [
                                                'value' => 'standard',
                                                'source' => 'static',
                                            ],
                                            'verticalAlign' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    [
                        'position' => 1,
                        'section_position' => 'main',
                        'type' => 'gallery-buybox',
                        'name' => 'Gallery buy box',
                        'locked' => 1,
                        'margin_top' => '20px',
                        'margin_bottom' => '0',
                        'margin_left' => '0',
                        'margin_right' => '0',
                        'background_media_mode' => 'cover',
                        'slots' => [
                            [
                                'type' => 'image-gallery',
                                'slot' => 'left',
                                'locked' => 1,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'zoom' => [
                                                'value' => true,
                                                'source' => 'static',
                                            ],
                                            'minHeight' => [
                                                'value' => '430px',
                                                'source' => 'static',
                                            ],
                                            'fullScreen' => [
                                                'value' => true,
                                                'source' => 'static',
                                            ],
                                            'displayMode' => [
                                                'value' => 'contain',
                                                'source' => 'static',
                                            ],
                                            'sliderItems' => [
                                                'value' => 'product.media',
                                                'source' => 'mapped',
                                            ],
                                            'verticalAlign' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                            'navigationDots' => [
                                                'value' => 'inside',
                                                'source' => 'static',
                                            ],
                                            'galleryPosition' => [
                                                'value' => 'left',
                                                'source' => 'static',
                                            ],
                                            'navigationArrows' => [
                                                'value' => 'inside',
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                    'de-DE' => [
                                        'config' => [
                                            'zoom' => [
                                                'value' => true,
                                                'source' => 'static',
                                            ],
                                            'minHeight' => [
                                                'value' => '430px',
                                                'source' => 'static',
                                            ],
                                            'fullScreen' => [
                                                'value' => true,
                                                'source' => 'static',
                                            ],
                                            'displayMode' => [
                                                'value' => 'contain',
                                                'source' => 'static',
                                            ],
                                            'sliderItems' => [
                                                'value' => 'product.media',
                                                'source' => 'mapped',
                                            ],
                                            'verticalAlign' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                            'navigationDots' => [
                                                'value' => 'inside',
                                                'source' => 'static',
                                            ],
                                            'galleryPosition' => [
                                                'value' => 'left',
                                                'source' => 'static',
                                            ],
                                            'navigationArrows' => [
                                                'value' => 'inside',
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                            [
                                'type' => 'buy-box',
                                'slot' => 'right',
                                'locked' => 1,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'product' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                            'alignment' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                    'de-DE' => [
                                        'config' => [
                                            'product' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                            'alignment' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    [
                        'position' => 2,
                        'section_position' => 'main',
                        'type' => 'product-description-reviews',
                        'name' => 'Product description and reviews',
                        'locked' => 1,
                        'margin_top' => '20px',
                        'margin_bottom' => '20px',
                        'margin_left' => '0',
                        'margin_right' => '0',
                        'background_media_mode' => 'cover',
                        'slots' => [
                            [
                                'type' => 'product-description-reviews',
                                'slot' => 'content',
                                'locked' => 1,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'product' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                            'alignment' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                    'de-DE' => [
                                        'config' => [
                                            'product' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                            'alignment' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    [
                        'position' => 3,
                        'section_position' => 'main',
                        'type' => 'cross-selling',
                        'name' => 'Cross selling',
                        'locked' => 1,
                        'margin_top' => '0',
                        'margin_bottom' => '0',
                        'margin_left' => '0',
                        'margin_right' => '0',
                        'background_media_mode' => 'cover',
                        'slots' => [
                            [
                                'type' => 'cross-selling',
                                'slot' => 'content',
                                'locked' => 1,
                                'translations' => [
                                    'en-GB' => [
                                        'config' => [
                                            'product' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                            'boxLayout' => [
                                                'value' => 'standard',
                                                'source' => 'static',
                                            ],
                                            'elMinWidth' => [
                                                'value' => '200px',
                                                'source' => 'static',
                                            ],
                                            'displayMode' => [
                                                'value' => 'standard',
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                    'de-DE' => [
                                        'config' => [
                                            'product' => [
                                                'value' => null,
                                                'source' => 'static',
                                            ],
                                            'boxLayout' => [
                                                'value' => 'standard',
                                                'source' => 'static',
                                            ],
                                            'elMinWidth' => [
                                                'value' => '200px',
                                                'source' => 'static',
                                            ],
                                            'displayMode' => [
                                                'value' => 'standard',
                                                'source' => 'static',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],
];
