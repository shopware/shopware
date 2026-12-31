<?php declare(strict_types=1);

namespace Shopware\Core\Migration\Baseline\V6_8\Seeder;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
class CustomerSeeder extends AbstractSeeder
{
    /**
     * The customer group every sales channel falls back to has the same id in every installation
     */
    public const DEFAULT_CUSTOMER_GROUP = 'cfbd5018d38d41d8adca10d94fc8bdd6';

    public function seed(Connection $connection): void
    {
        $this->insertEntities($connection, 'salutation', 'salutation_key', $this->load('salutation'));

        $customerGroupId = Uuid::fromHexToBytes(self::DEFAULT_CUSTOMER_GROUP);
        $this->insert($connection, 'customer_group', [
            'id' => $customerGroupId,
            'display_gross' => 1,
            'registration_active' => 0,
            'price_basis' => 'gross',
        ]);
        $this->translate($connection, 'customer_group_translation', ['customer_group_id' => $customerGroupId], [
            self::LOCALE_SYSTEM => ['name' => 'Standard customer group'],
            'de-DE' => ['name' => 'Standard-Kundengruppe'],
        ]);
    }
}
