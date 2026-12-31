<?php declare(strict_types=1);

/**
 * The default templates of the SEO URLs.
 */
return [
    [
        'route_name' => 'frontend.landing.page',
        'entity_name' => 'landing_page',
        'template' => '{{ landingPage.translated.url }}',
        'is_valid' => 1,
        'is_headless' => 0,
    ],
    [
        'route_name' => 'store-api.product.detail',
        'entity_name' => 'product',
        'template' => '{{ product.translated.name }}/{{ product.productNumber }}',
        'is_valid' => 1,
        'is_headless' => 1,
    ],
    [
        'route_name' => 'store-api.category.detail',
        'entity_name' => 'category',
        'template' => '{% for part in category.seoBreadcrumb %}{{ part }}/{% endfor %}',
        'is_valid' => 1,
        'is_headless' => 1,
    ],
    [
        'route_name' => 'store-api.landing-page.detail',
        'entity_name' => 'landing_page',
        'template' => '{{ landingPage.translated.url }}',
        'is_valid' => 1,
        'is_headless' => 1,
    ],
];
