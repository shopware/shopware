<?php declare(strict_types=1);

use Shopware\Administration\Migration\Baseline\V6_8\Seeder\MailTemplateSeeder;

/*
 * The seeders which create the base data of the administration, in the order of their execution.
 * They are executed after the seeders of the core.
 */
return [
    MailTemplateSeeder::class,
];
