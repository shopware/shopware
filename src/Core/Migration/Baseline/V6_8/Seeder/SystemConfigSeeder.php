<?php declare(strict_types=1);

namespace Shopware\Core\Migration\Baseline\V6_8\Seeder;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
class SystemConfigSeeder extends AbstractSeeder
{
    /**
     * Entries a covered migration has changed after they were created
     */
    private const CHANGED_BY_MIGRATIONS = ['core.cart.wishlistEnabled', 'core.scheduled_indexers'];

    public function seed(Connection $connection): void
    {
        $config = $this->load('system_config');

        // Like the migrations: empty filter options are only disabled and partial data loading is only enabled
        // if the installer creates the database.
        $config['core.listing.disableEmptyFilterOptions'] = ['_value' => $this->isInstallation()];
        if ($this->isInstallation()) {
            $config['core.listing.partialDataLoading'] = ['_value' => true];
        }

        foreach ($config as $key => $value) {
            $this->insert($connection, 'system_config', [
                'id' => $this->id(),
                'configuration_key' => $key,
                'configuration_value' => $this->resolveReferences($connection, $value),
                'updated_at' => \in_array($key, self::CHANGED_BY_MIGRATIONS, true) ? true : null,
            ]);
        }

        // identifies the cache of this installation
        $this->insert($connection, 'app_config', ['key' => 'cache-id', 'value' => Uuid::randomHex()], false);
    }
}
