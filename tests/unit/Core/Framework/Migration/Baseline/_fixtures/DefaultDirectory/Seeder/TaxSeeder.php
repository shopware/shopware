<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Migration\Baseline\_fixtures\DefaultDirectory\Seeder;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\Baseline\AbstractBaselineSeeder;

/**
 * Seeder without an own configuration: it reads its data from the directory `data` next to its own directory.
 *
 * @internal
 */
class TaxSeeder extends AbstractBaselineSeeder
{
    public function seed(Connection $connection): void
    {
        $this->insertEntities($connection, 'tax', 'name', $this->load('tax'));
    }
}
