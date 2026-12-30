<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Migration\Baseline;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * Creates a part of the base data of a fresh installation, on top of the schema of the same baseline.
 *
 * Seeders are frozen together with the schema of their baseline: migrations that are added after the
 * baseline run on top of the seeded data. Therefore a seeder has to write with plain SQL through the given
 * connection and must never use the DAL, whose entity definitions describe the current schema.
 */
#[Package('framework')]
interface BaselineSeeder
{
    public function seed(Connection $connection): void;
}
