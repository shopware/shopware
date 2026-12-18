<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Util\Database\Column;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1758018339ContentLayout;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(Migration1758018339ContentLayout::class)]
class Migration1758018339ContentLayoutTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1758018339, (new Migration1758018339ContentLayout())->getCreationTimestamp());
    }

    public function testMigration(): void
    {
        $migration = new Migration1758018339ContentLayout();

        // content_layout is referenced by foreign keys from the *_content_layout assignment tables;
        // disable foreign key checks so the parent table can be dropped without touching its dependents
        $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');

        try {
            $this->connection->executeStatement('DROP TABLE IF EXISTS `content_layout`');

            static::assertFalse(TableHelper::tableExists($this->connection, 'content_layout'));

            $migration->update($this->connection);
            $migration->update($this->connection);

            static::assertTrue(TableHelper::tableExists($this->connection, 'content_layout'));

            $table = TableHelper::getTable($this->connection, 'content_layout');
            static::assertSame(
                ['id', 'name', 'version', 'layout', 'root_source', 'root_associations', 'created_at', 'updated_at'],
                array_map(static fn (Column $column): string => $column->name, $table->columns),
            );

            static::assertTrue(TableHelper::columnExists($this->connection, 'content_layout', 'id'));
            static::assertTrue(TableHelper::columnExists($this->connection, 'content_layout', 'name'));
            static::assertTrue(TableHelper::columnExists($this->connection, 'content_layout', 'version'));
            static::assertTrue(TableHelper::columnExists($this->connection, 'content_layout', 'layout'));
            static::assertTrue(TableHelper::columnExists($this->connection, 'content_layout', 'root_source'));
            static::assertTrue(TableHelper::columnExists($this->connection, 'content_layout', 'created_at'));
            static::assertTrue(TableHelper::columnExists($this->connection, 'content_layout', 'updated_at'));

            // root_source is NOT NULL with no column default: it is a Required field, so every DAL write supplies it.
            $rootSource = TableHelper::getColumnOfTable($this->connection, 'content_layout', 'root_source');
            static::assertTrue($rootSource->isNotNull);
            static::assertNull($rootSource->defaultValue);

            $rootAssociations = TableHelper::getColumnOfTable($this->connection, 'content_layout', 'root_associations');
            static::assertTrue($rootAssociations->isNotNull);
            static::assertNull($rootAssociations->defaultValue);

            $insertWithoutRootAssociations = static function (Connection $connection): void {
                $connection->executeStatement(
                    'INSERT INTO `content_layout` (`id`, `name`, `version`, `layout`, `root_source`, `created_at`)
                        VALUES (:id, \'name\', \'1\', \'{}\', \'product\', NOW(3))',
                    ['id' => Uuid::randomBytes()],
                );
            };

            try {
                $insertWithoutRootAssociations($this->connection);
                static::fail('An insert without root_associations must be rejected');
            } catch (NotNullConstraintViolationException) {
                // expected
            }

            // No entity field maps `schema`, so the table does not carry the column.
            static::assertFalse(TableHelper::columnExists($this->connection, 'content_layout', 'schema'));

            static::assertTrue(
                TableHelper::indexExists($this->connection, 'content_layout', 'uniq.content_layout.name_version'),
                'Unique index on (name, version) must exist',
            );
        } finally {
            // restore the parent table so its dependents keep a consistent schema, then re-enable enforcement
            try {
                $migration->update($this->connection);
            } finally {
                $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
            }
        }
    }
}
