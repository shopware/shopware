<?php declare(strict_types=1);

namespace Shopware\Core\Migration\Baseline\V6_8\Seeder;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
class CurrencySeeder extends AbstractSeeder
{
    public function seed(Connection $connection): void
    {
        $this->insertEntities($connection, 'currency', 'iso_code', $this->load('currency'), [
            'EUR' => Uuid::fromHexToBytes(Defaults::CURRENCY),
        ]);
    }
}
