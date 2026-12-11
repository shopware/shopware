<?php declare(strict_types=1);

namespace Shopware\Core\System\CustomEntity\Schema;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Schema\Schema;
use Shopware\Core\Framework\Adapter\Lock\LockManager;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * @phpstan-import-type CustomEntityField from SchemaUpdater
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\System\CustomEntity\CustomEntityTest
 */
#[Package('framework')]
class CustomEntitySchemaUpdater
{
    private const COMMENT = 'custom-entity-element';

    public function __construct(
        private readonly Connection $connection,
        private readonly LockManager $lockManager,
        private readonly SchemaUpdater $schemaUpdater
    ) {
    }

    public function update(): void
    {
        $this->lock(function (): void {
            /** @var list<array{name: string, fields: string}> $tables */
            $tables = $this->connection->fetchAllAssociative('SELECT name, fields FROM custom_entity');

            $schema = new Schema($this->connection->createSchemaManager()->introspectTables());

            $updated = $this->schemaUpdater->applyCustomEntities($this->cleanup($schema), $tables);
            $this->applyNewSchema($schema, $updated);
        });
    }

    private function lock(\Closure $closure): void
    {
        $lock = $this->lockManager->acquire('custom-entity::schema-update', ttl: 30, blocking: true);

        if ($lock !== null) {
            $closure();

            $lock->release();
        }
    }

    private function applyNewSchema(Schema $baseSchema, Schema $update): void
    {
        $schemaManager = $this->connection->createSchemaManager();
        $queries = $this->getPlatform()->getAlterSchemaSQL($schemaManager->createComparator()->compareSchemas($baseSchema, $update));

        // Store the current value of foreign key checks and disable them
        // This is a temporary fix until there is answer for https://github.com/doctrine/dbal/issues/6706
        $currentForeignKeyChecks = $this->connection->fetchOne('SELECT @@FOREIGN_KEY_CHECKS');
        $this->connection->executeQuery('SET FOREIGN_KEY_CHECKS = 0');

        foreach ($queries as $query) {
            try {
                $this->connection->executeStatement($query);
            } catch (Exception $e) {
                // there seems to be a timing issue in sql when dropping a foreign key which relates to an index.
                // Sometimes the index exists no more when doctrine tries to drop it after dropping the foreign key.
                if (!\str_contains($e->getMessage(), 'An exception occurred while executing \'DROP INDEX IDX_')) {
                    // Restore the original value of foreign key checks
                    $this->connection->executeQuery('SET FOREIGN_KEY_CHECKS = ' . $currentForeignKeyChecks);

                    throw $e;
                }
            }
        }
        // Restore the original value of foreign key checks
        $this->connection->executeQuery('SET FOREIGN_KEY_CHECKS = ' . $currentForeignKeyChecks);
    }

    private function getPlatform(): AbstractPlatform
    {
        return $this->connection->getDatabasePlatform();
    }

    private function cleanup(Schema $schema): Schema
    {
        $editor = null;
        foreach ($schema->getTables() as $table) {
            if ($table->getComment() === self::COMMENT) {
                $editor ??= $schema->edit();
                $editor->dropTable($table->getObjectName());

                continue;
            }

            $changes = null;
            foreach ($table->getForeignKeys() as $foreignKey) {
                $foreignKeyName = $foreignKey->getObjectName();
                if ($foreignKeyName === null) {
                    continue;
                }
                if (\str_starts_with($foreignKeyName->getIdentifier()->getValue(), 'fk_ce_')) {
                    $changes ??= $table->edit();
                    $changes->dropForeignKeyConstraint($foreignKeyName);
                }
            }

            foreach ($table->getColumns() as $column) {
                if ($column->getComment() === self::COMMENT) {
                    $changes ??= $table->edit();
                    $changes->dropColumn($column->getObjectName());
                }
            }

            if ($changes !== null) {
                $editor ??= $schema->edit();
                $editor->dropTable($table->getObjectName())->addTable($changes->create());
            }
        }

        return $editor?->create() ?? $schema;
    }
}
