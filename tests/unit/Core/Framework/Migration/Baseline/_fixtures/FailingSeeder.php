<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Migration\Baseline\_fixtures;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\Baseline\BaselineSeeder;

/**
 * Seeder of the baseline fixtures, it stops the import of a baseline.
 *
 * @internal
 */
class FailingSeeder implements BaselineSeeder
{
    public function seed(Connection $connection): void
    {
        throw new \RuntimeException('The seeder failed');
    }
}
