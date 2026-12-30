<?php declare(strict_types=1);

namespace Shopware\Core\System\CustomEntity\Schema;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Schema\Schema;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Lock\LockFactory;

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

    private const ASSOCIATION_TYPES = ['many-to-one', 'one-to-many', 'many-to-many', 'one-to-one'];

    public function __construct(
        private readonly Connection $connection,
        private readonly LockFactory $lockFactory,
        private readonly SchemaUpdater $schemaUpdater
    ) {
    }

    public function update(): void
    {
        $this->lock(function (): void {
            /** @var list<array{name: string, fields: string}> $tables */
            $tables = $this->connection->fetchAllAssociative('SELECT name, fields FROM custom_entity');

            $schema = $this->introspectRelevantSchema($tables);
            if ($tables === [] && $schema->getTables() === []) {
                return;
            }

            $updated = $this->schemaUpdater->applyCustomEntities($this->cleanup($schema), $tables);
            $this->applyNewSchema($schema, $updated);
        });
    }

    private function lock(\Closure $closure): void
    {
        $lock = $this->lockFactory->createLock('custom-entity::schema-update', 30);

        if ($lock->acquire(true)) {
            $closure();

            $lock->release();
        }
    }

    private function applyNewSchema(Schema $baseSchema, Schema $update): void
    {
        $schemaManager = $this->connection->createSchemaManager();
        $queries = $this->getPlatform()->getAlterSchemaSQL($schemaManager->createComparator()->compareSchemas($baseSchema, $update));
        if ($queries === []) {
            return;
        }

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

    /**
     * @param list<array{name: string, fields: string}> $customEntities
     */
    private function introspectRelevantSchema(array $customEntities): Schema
    {
        $schemaManager = $this->connection->createSchemaManager();
        if (!$this->getPlatform() instanceof AbstractMySQLPlatform) {
            return new Schema($schemaManager->introspectTables());
        }

        $desiredTables = $this->collectDesiredTableNames($customEntities);
        $params = ['comment' => self::COMMENT];
        $types = [];

        $tableFilter = 'TABLE_COMMENT = :comment';
        if ($desiredTables !== []) {
            $tableFilter = '(TABLE_COMMENT = :comment OR LOWER(TABLE_NAME) IN (:tables))';
            $params['tables'] = $desiredTables;
            $types['tables'] = ArrayParameterType::STRING;
        }

        /** @var list<string> $tableNames */
        $tableNames = $this->connection->fetchFirstColumn(
            \sprintf(
                'SELECT TABLE_NAME FROM information_schema.TABLES
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = \'BASE TABLE\' AND %s
                UNION
                SELECT TABLE_NAME FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_COMMENT = :comment
                UNION
                SELECT TABLE_NAME FROM information_schema.TABLE_CONSTRAINTS
                    WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = \'FOREIGN KEY\' AND LEFT(CONSTRAINT_NAME, 6) = \'fk_ce_\'',
                $tableFilter,
            ),
            $params,
            $types,
        );

        $tables = [];
        foreach ($tableNames as $tableName) {
            if ($tableName === '') {
                continue;
            }

            $tables[] = $schemaManager->introspectTableByQuotedName($tableName);
        }

        return new Schema($tables);
    }

    /**
     * @param list<array{name: string, fields: string}> $customEntities
     *
     * @return list<string>
     */
    private function collectDesiredTableNames(array $customEntities): array
    {
        $tableNames = [];
        $hasTranslatable = false;

        foreach ($customEntities as $customEntity) {
            $entityName = strtolower($customEntity['name']);
            if ($entityName !== '') {
                $tableNames[$entityName] = true;
            }

            $fields = \json_decode($customEntity['fields'], true);
            if (!\is_array($fields)) {
                continue;
            }

            foreach ($fields as $field) {
                if (!\is_array($field)) {
                    continue;
                }

                if (($field['translatable'] ?? false) === true) {
                    $hasTranslatable = true;
                    if ($entityName !== '') {
                        $tableNames[$entityName . '_translation'] = true;
                    }
                }

                $type = $field['type'] ?? null;
                if (!\is_string($type) || !\in_array($type, self::ASSOCIATION_TYPES, true)) {
                    continue;
                }

                $reference = $field['reference'] ?? null;
                if (\is_string($reference) && $reference !== '') {
                    $tableNames[strtolower($reference)] = true;
                }

                $fieldName = $field['name'] ?? null;
                if ($type === 'many-to-many' && $entityName !== '' && \is_string($fieldName) && $fieldName !== '') {
                    $tableNames[$entityName . '_' . strtolower($fieldName)] = true;
                }
            }
        }

        if ($hasTranslatable) {
            $tableNames['language'] = true;
        }

        return array_keys($tableNames);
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
