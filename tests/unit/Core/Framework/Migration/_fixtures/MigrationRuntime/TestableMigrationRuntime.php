<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Migration\_fixtures\MigrationRuntime;

use Shopware\Core\Framework\Migration\MigrationRuntime;
use Shopware\Core\Framework\Migration\MigrationSource;

/**
 * Fixture for MigrationRuntimeTest — the executable-migration lookup is a DB query,
 * so the list is injected here to unit-test the execution/error behaviour around it.
 *
 * @internal
 */
class TestableMigrationRuntime extends MigrationRuntime
{
    /**
     * @var list<string>
     */
    public array $executableMigrations = [];

    /**
     * @var list<string>
     */
    public array $executableDestructiveMigrations = [];

    public bool $storageEngineSet = false;

    /**
     * @return list<string>
     */
    public function getExecutableMigrations(MigrationSource $source, ?int $until = null, ?int $limit = null): array
    {
        return $this->executableMigrations;
    }

    /**
     * @return list<string>
     */
    public function getExecutableDestructiveMigrations(MigrationSource $source, ?int $until = null, ?int $limit = null): array
    {
        return $this->executableDestructiveMigrations;
    }

    protected function setDefaultStorageEngine(): void
    {
        $this->storageEngineSet = true;
    }
}
