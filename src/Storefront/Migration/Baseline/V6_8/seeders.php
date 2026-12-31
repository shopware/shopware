<?php declare(strict_types=1);

use Shopware\Storefront\Migration\Baseline\V6_8\Seeder\SeoUrlTemplateSeeder;
use Shopware\Storefront\Migration\Baseline\V6_8\Seeder\ThemeSeeder;

/*
 * The seeders which create the base data of the storefront, in the order of their execution.
 * They are executed after the seeders of the core.
 */
return [
    ThemeSeeder::class,
    SeoUrlTemplateSeeder::class,
];
