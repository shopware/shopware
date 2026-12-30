<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Migration\Baseline\_fixtures;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\Baseline\BaselineSeeder;

/**
 * Seeder of the baseline fixtures, it makes visible when and with which connection a baseline is seeded.
 *
 * @internal
 */
class RecordingSeeder implements BaselineSeeder
{
    public function seed(Connection $connection): void
    {
        $connection->executeStatement('INSERT INTO `core` (`id`) VALUES (1)');
    }
}
