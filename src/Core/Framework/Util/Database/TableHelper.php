<?php

declare(strict_types=1);

namespace Shopware\Core\Framework\Util\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DatabaseRequired;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Column as DbalColumn;
use Doctrine\DBAL\Schema\Exception\ColumnDoesNotExist;
use Doctrine\DBAL\Schema\Exception\ForeignKeyDoesNotExist;
use Doctrine\DBAL\Schema\Exception\IndexDoesNotExist;
use Doctrine\DBAL\Schema\Exception\TableDoesNotExist;
use Doctrine\DBAL\Schema\ForeignKeyConstraint as DbalForeignKeyConstraint;
use Doctrine\DBAL\Schema\Index as DbalIndex;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\UtilException;

/**
 * Covered by {@see \Shopware\Tests\Integration\Core\Framework\Util\Database\TableHelperTest}
 *
 * @final
 *
 * @internal
 *
 * @template TPlatform of AbstractPlatform
 */
#[Package('framework')]
class TableHelper
{
    private function __construct()
    {
    }

    /**
     * @throws TableHelperException
     */
    public static function tableExists(Connection $connection, string $tableName): bool
    {
        try {
            $schemaManager = self::getSchemaManager($connection);

            return self::doesTableExist($connection, $schemaManager, $tableName, __METHOD__);
        } catch (TableHelperException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw UtilException::databaseTableHelperException(__FUNCTION__, $e);
        }
    }

    /**
     * @param non-empty-string $tableName
     *
     * @throws TableHelperException
     */
    public static function getTable(Connection $connection, string $tableName): Table
    {
        try {
            $dbalTable = self::getSchemaManager($connection)->introspectTableByUnquotedName($tableName);

            return new Table(
                columns: array_map(static function (DbalColumn $dbalColumn): Column {
                    return Column::createFromDbalColumn($dbalColumn);
                }, $dbalTable->getColumns()),
                indexes: array_values(array_map(static function (DbalIndex $dbalIndex): Index {
                    return Index::createFromDbalIndex($dbalIndex);
                }, $dbalTable->getIndexes()))
            );
        } catch (TableHelperException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw UtilException::databaseTableHelperException(__FUNCTION__, $e);
        }
    }

    /**
     * @param non-empty-string $table
     *
     * @throws TableHelperException
     */
    public static function columnExists(Connection $connection, string $table, string $columnName): bool
    {
        try {
            $schemaManager = self::getSchemaManager($connection);
            $normalizedColumn = self::normalizeIdentifier($columnName);

            if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
                return self::fetchMySqlExists(
                    $connection,
                    <<<'SQL'
                    SELECT 1
                    FROM information_schema.COLUMNS c
                    INNER JOIN information_schema.TABLES t
                        ON t.TABLE_NAME = c.TABLE_NAME
                        AND CONVERT(t.TABLE_NAME USING binary) = CONVERT(c.TABLE_NAME USING binary)
                    WHERE c.TABLE_SCHEMA = DATABASE()
                        AND t.TABLE_SCHEMA = DATABASE()
                        AND c.TABLE_NAME = :table
                        AND t.TABLE_NAME = :table
                        AND c.COLUMN_NAME = :column
                        AND t.TABLE_TYPE = 'BASE TABLE'
                    LIMIT 1
                    SQL,
                    ['table' => $table, 'column' => $normalizedColumn],
                    __METHOD__,
                );
            }

            return self::findColumn($schemaManager->introspectTableColumnsByUnquotedName($table), $normalizedColumn) !== null;
        } catch (TableHelperException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw UtilException::databaseTableHelperException(__FUNCTION__, $e);
        }
    }

    /**
     * @param non-empty-string $table
     *
     * @throws TableHelperException
     */
    public static function getColumnOfTable(Connection $connection, string $table, string $columnName): Column
    {
        try {
            $columns = self::getSchemaManager($connection)->introspectTableColumnsByUnquotedName($table);
            if ($columns === []) {
                throw TableDoesNotExist::new($table);
            }

            $normalizedColumn = self::normalizeIdentifier($columnName);
            $dbalColumn = self::findColumn($columns, $normalizedColumn);
            if ($dbalColumn === null) {
                throw ColumnDoesNotExist::new($normalizedColumn, $table);
            }

            return Column::createFromDbalColumn($dbalColumn);
        } catch (TableHelperException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw UtilException::databaseTableHelperException(__FUNCTION__, $e);
        }
    }

    /**
     * @param non-empty-string $table
     *
     * @throws TableHelperException
     */
    public static function indexExists(Connection $connection, string $table, string $indexName): bool
    {
        try {
            $schemaManager = self::getSchemaManager($connection);
            $normalizedIndex = self::normalizeIdentifier($indexName);

            if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
                return self::fetchMySqlExists(
                    $connection,
                    'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND INDEX_NAME = :index LIMIT 1',
                    ['table' => $table, 'index' => $normalizedIndex],
                    __METHOD__,
                );
            }

            return $schemaManager->introspectTableByUnquotedName($table)->hasIndex($indexName);
        } catch (TableHelperException $e) {
            throw $e;
        } catch (TableDoesNotExist) {
            return false;
        } catch (\Throwable $e) {
            throw UtilException::databaseTableHelperException(__FUNCTION__, $e);
        }
    }

    /**
     * @param non-empty-string $table
     *
     * @throws TableHelperException
     */
    public static function getIndexOfTable(Connection $connection, string $table, string $indexName): Index
    {
        try {
            $schemaManager = self::getSchemaManager($connection);
            $normalizedIndex = self::normalizeIdentifier($indexName);

            if ($normalizedIndex === 'primary') {
                $dbalIndex = $schemaManager->introspectTableByUnquotedName($table)->getIndex($indexName);

                return Index::createFromDbalIndex($dbalIndex);
            }

            $dbalIndex = self::findIndex($schemaManager->introspectTableIndexesByUnquotedName($table), $normalizedIndex);
            if ($dbalIndex === null) {
                if (!self::doesTableExist($connection, $schemaManager, $table, __METHOD__)) {
                    throw TableDoesNotExist::new($table);
                }

                throw IndexDoesNotExist::new($normalizedIndex, $table);
            }

            return Index::createFromDbalIndex($dbalIndex);
        } catch (TableHelperException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw UtilException::databaseTableHelperException(__FUNCTION__, $e);
        }
    }

    /**
     * @param non-empty-string $table
     * @param list<string> $spansColumns
     *
     * @throws TableHelperException
     */
    public static function indexSpansColumns(Connection $connection, string $table, string $indexName, array $spansColumns): bool
    {
        try {
            $schemaManager = self::getSchemaManager($connection);
            $normalizedIndex = self::normalizeIdentifier($indexName);

            if ($normalizedIndex === 'primary') {
                return $schemaManager->introspectTableByUnquotedName($table)->getIndex($indexName)->spansColumns($spansColumns);
            }

            $dbalIndex = self::findIndex($schemaManager->introspectTableIndexesByUnquotedName($table), $normalizedIndex);
            if ($dbalIndex === null) {
                if (!self::doesTableExist($connection, $schemaManager, $table, __METHOD__)) {
                    return false;
                }

                throw IndexDoesNotExist::new($normalizedIndex, $table);
            }

            return $dbalIndex->spansColumns($spansColumns);
        } catch (TableHelperException $e) {
            throw $e;
        } catch (TableDoesNotExist) {
            return false;
        } catch (\Throwable $e) {
            throw UtilException::databaseTableHelperException(__FUNCTION__, $e);
        }
    }

    /**
     * @param non-empty-string $table
     *
     * @throws TableHelperException
     */
    public static function foreignKeyExists(Connection $connection, string $table, string $foreignKeyName): bool
    {
        try {
            $schemaManager = self::getSchemaManager($connection);
            $normalizedForeignKey = self::normalizeIdentifier($foreignKeyName);

            if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
                return self::fetchMySqlExists(
                    $connection,
                    'SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND CONSTRAINT_NAME = :foreignKey AND CONSTRAINT_TYPE = \'FOREIGN KEY\' LIMIT 1',
                    ['table' => $table, 'foreignKey' => $normalizedForeignKey],
                    __METHOD__,
                );
            }

            return self::findForeignKey($schemaManager->introspectTableForeignKeyConstraintsByUnquotedName($table), $normalizedForeignKey) !== null;
        } catch (TableHelperException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw UtilException::databaseTableHelperException(__FUNCTION__, $e);
        }
    }

    /**
     * Checks if a foreign key exists by column relationships rather than by foreign key name.
     *
     * @param non-empty-string $table
     * @param list<string> $localColumns
     * @param list<string> $foreignColumns
     *
     * @throws TableHelperException
     */
    public static function foreignKeyExistsByColumns(
        Connection $connection,
        string $table,
        array $localColumns,
        string $foreignTable,
        array $foreignColumns
    ): bool {
        try {
            $foreignKeys = self::getSchemaManager($connection)->introspectTableForeignKeyConstraintsByUnquotedName($table);

            foreach ($foreignKeys as $foreignKey) {
                $referencingColumns = array_map(
                    static fn (UnqualifiedName $col): string => $col->getIdentifier()->getValue(),
                    $foreignKey->getReferencingColumnNames()
                );
                $referencedColumns = array_map(
                    static fn (UnqualifiedName $col): string => $col->getIdentifier()->getValue(),
                    $foreignKey->getReferencedColumnNames()
                );
                $referencedTable = $foreignKey->getReferencedTableName()->getUnqualifiedName()->getValue();

                if ($referencingColumns === $localColumns
                    && $referencedTable === $foreignTable
                    && $referencedColumns === $foreignColumns
                ) {
                    return true;
                }
            }

            return false;
        } catch (TableHelperException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw UtilException::databaseTableHelperException(__FUNCTION__, $e);
        }
    }

    /**
     * @param non-empty-string $table
     *
     * @throws TableHelperException
     */
    public static function getForeignKeyOfTable(Connection $connection, string $table, string $foreignKeyName): ForeignKey
    {
        try {
            $schemaManager = self::getSchemaManager($connection);
            $normalizedForeignKey = self::normalizeIdentifier($foreignKeyName);
            $dbalForeignKey = self::findForeignKey($schemaManager->introspectTableForeignKeyConstraintsByUnquotedName($table), $normalizedForeignKey);
            if ($dbalForeignKey === null) {
                if (!self::doesTableExist($connection, $schemaManager, $table, __METHOD__)) {
                    throw TableDoesNotExist::new($table);
                }

                throw ForeignKeyDoesNotExist::new($normalizedForeignKey, $table);
            }

            return new ForeignKey(
                referencingColumnNames: array_map(static function (UnqualifiedName $columnName): string {
                    return $columnName->getIdentifier()->getValue();
                }, $dbalForeignKey->getReferencingColumnNames()),
                referencedTableName: $dbalForeignKey->getReferencedTableName()->getUnqualifiedName()->getValue(),
                referencedColumnNames: array_map(static function (UnqualifiedName $columnName): string {
                    return $columnName->getIdentifier()->getValue();
                }, $dbalForeignKey->getReferencedColumnNames()),
                onDeleteAction: $dbalForeignKey->getOnDeleteAction()->value,
            );
        } catch (TableHelperException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw UtilException::databaseTableHelperException(__FUNCTION__, $e);
        }
    }

    /**
     * @param AbstractSchemaManager<TPlatform> $schemaManager
     */
    private static function doesTableExist(Connection $connection, AbstractSchemaManager $schemaManager, string $tableName, string $method): bool
    {
        if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            return self::fetchMySqlExists(
                $connection,
                'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND TABLE_TYPE = \'BASE TABLE\' LIMIT 1',
                ['table' => $tableName],
                $method,
            );
        }

        return $schemaManager->tableExists($tableName);
    }

    /**
     * @param array<string, string> $params
     */
    private static function fetchMySqlExists(Connection $connection, string $existsSql, array $params, string $method): bool
    {
        $row = $connection->fetchNumeric(
            \sprintf('SELECT DATABASE(), EXISTS (%s)', $existsSql),
            $params,
        );

        if ($row === false || $row[0] === null) {
            throw DatabaseRequired::new($method);
        }

        return (bool) $row[1];
    }

    private static function normalizeIdentifier(string $identifier): string
    {
        return strtolower(str_replace(['`', '"', '[', ']'], '', $identifier));
    }

    /**
     * @param list<DbalColumn> $columns
     */
    private static function findColumn(array $columns, string $normalizedName): ?DbalColumn
    {
        foreach ($columns as $column) {
            if (strtolower($column->getObjectName()->getIdentifier()->getValue()) === $normalizedName) {
                return $column;
            }
        }

        return null;
    }

    /**
     * @param list<DbalIndex> $indexes
     */
    private static function findIndex(array $indexes, string $normalizedName): ?DbalIndex
    {
        foreach ($indexes as $index) {
            if (strtolower($index->getObjectName()->getIdentifier()->getValue()) === $normalizedName) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param list<DbalForeignKeyConstraint> $foreignKeys
     */
    private static function findForeignKey(array $foreignKeys, string $normalizedName): ?DbalForeignKeyConstraint
    {
        foreach ($foreignKeys as $foreignKey) {
            $name = $foreignKey->getObjectName()?->getIdentifier()->getValue();
            if ($name !== null && strtolower($name) === $normalizedName) {
                return $foreignKey;
            }
        }

        return null;
    }

    /**
     * @throws TableHelperException
     *
     * @return AbstractSchemaManager<TPlatform>
     */
    private static function getSchemaManager(Connection $connection): AbstractSchemaManager
    {
        try {
            return $connection->createSchemaManager();
        } catch (\Throwable $e) {
            throw UtilException::databaseTableHelperException(__FUNCTION__, $e);
        }
    }
}
