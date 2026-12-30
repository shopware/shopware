<?php declare(strict_types=1);

use Shopware\Core\Migration\Baseline\V6_8\Seeder\CheckoutSeeder;
use Shopware\Core\Migration\Baseline\V6_8\Seeder\CmsSeeder;
use Shopware\Core\Migration\Baseline\V6_8\Seeder\CountrySeeder;
use Shopware\Core\Migration\Baseline\V6_8\Seeder\CurrencySeeder;
use Shopware\Core\Migration\Baseline\V6_8\Seeder\CustomerSeeder;
use Shopware\Core\Migration\Baseline\V6_8\Seeder\DocumentSeeder;
use Shopware\Core\Migration\Baseline\V6_8\Seeder\FlowSeeder;
use Shopware\Core\Migration\Baseline\V6_8\Seeder\LanguageSeeder;
use Shopware\Core\Migration\Baseline\V6_8\Seeder\MailSeeder;
use Shopware\Core\Migration\Baseline\V6_8\Seeder\MediaSeeder;
use Shopware\Core\Migration\Baseline\V6_8\Seeder\NumberRangeSeeder;
use Shopware\Core\Migration\Baseline\V6_8\Seeder\ProductSeeder;
use Shopware\Core\Migration\Baseline\V6_8\Seeder\RuleSeeder;
use Shopware\Core\Migration\Baseline\V6_8\Seeder\SalesChannelSeeder;
use Shopware\Core\Migration\Baseline\V6_8\Seeder\StateMachineSeeder;
use Shopware\Core\Migration\Baseline\V6_8\Seeder\SystemConfigSeeder;
use Shopware\Core\Migration\Baseline\V6_8\Seeder\TaxSeeder;

// The seeders of the base data, in the order they are executed: a seeder may reference the entities of the ones before it.
return [
    LanguageSeeder::class,
    CurrencySeeder::class,
    CountrySeeder::class,
    TaxSeeder::class,
    CustomerSeeder::class,
    NumberRangeSeeder::class,
    StateMachineSeeder::class,
    RuleSeeder::class,
    CheckoutSeeder::class,
    MediaSeeder::class,
    CmsSeeder::class,
    MailSeeder::class,
    FlowSeeder::class,
    DocumentSeeder::class,
    ProductSeeder::class,
    SystemConfigSeeder::class,
    SalesChannelSeeder::class,
];
