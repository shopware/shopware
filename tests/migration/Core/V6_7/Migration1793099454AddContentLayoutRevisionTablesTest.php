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
use Shopware\Core\Migration\V6_7\Migration1793099454AddContentLayoutRevisionTables;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1793099454AddContentLayoutRevisionTables::class)]
class Migration1793099454AddContentLayoutRevisionTablesTest extends TestCase
{
    private const TABLES = [
        'content_layout_revision' => ['id', 'content_layout_id', 'parent_id', 'layout', 'root_associations', 'created_by_id', 'published_at', 'published_by_id', 'last_live_at', 'live_sequence', 'live_epoch', 'live_content_layout_id', 'created_at'],
        'content_layout_draft' => ['id', 'content_layout_id', 'name', 'created_by_id', 'base_revision_id', 'head_revision_id', 'live_at_open_revision_id', 'live_epoch_at_open', 'created_at', 'updated_at'],
    ];

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1793099454, (new Migration1793099454AddContentLayoutRevisionTables())->getCreationTimestamp());
    }

    public function testUpdateCreatesTheTablesOnEveryRun(): void
    {
        $this->recreatingTheTables(function (Migration1793099454AddContentLayoutRevisionTables $migration): void {
            $migration->update($this->connection);
            $migration->update($this->connection);

            foreach (self::TABLES as $table => $columns) {
                static::assertSame(
                    $columns,
                    array_map(static fn (Column $column): string => $column->name, TableHelper::getTable($this->connection, $table)->columns),
                    $table,
                );
            }
        });
    }

    public function testTheLiveKeyAllowsOneLiveRevisionPerLayout(): void
    {
        $this->recreatingTheTables(function (Migration1793099454AddContentLayoutRevisionTables $migration): void {
            $migration->update($this->connection);

            static::assertSame(
                'UNIQUE',
                TableHelper::getIndexOfTable($this->connection, 'content_layout_revision', 'uniq.content_layout_revision.live_content_layout_id')->type,
            );
            static::assertTrue(TableHelper::indexSpansColumns($this->connection, 'content_layout_revision', 'uniq.content_layout_revision.live_content_layout_id', ['live_content_layout_id']));
        });
    }

    public function testTheRevisionTreeMustBeValidJson(): void
    {
        $this->recreatingTheTables(function (Migration1793099454AddContentLayoutRevisionTables $migration): void {
            $migration->update($this->connection);

            $clause = $this->connection->fetchOne(
                'SELECT `check`.`CHECK_CLAUSE`
                    FROM information_schema.TABLE_CONSTRAINTS `constraint`
                    INNER JOIN information_schema.CHECK_CONSTRAINTS `check`
                        ON `check`.`CONSTRAINT_SCHEMA` = `constraint`.`CONSTRAINT_SCHEMA` AND `check`.`CONSTRAINT_NAME` = `constraint`.`CONSTRAINT_NAME`
                    WHERE `constraint`.`TABLE_SCHEMA` = DATABASE() AND `constraint`.`TABLE_NAME` = \'content_layout_revision\'
                        AND `constraint`.`CONSTRAINT_TYPE` = \'CHECK\' AND `constraint`.`CONSTRAINT_NAME` = \'json.content_layout_revision.layout\'',
            );

            static::assertIsString($clause);
            static::assertMatchesRegularExpression('/^json_valid\(`layout`\)$/i', $clause);
        });
    }

    public function testTheRevisionRootAssociationsAreRequiredValidJson(): void
    {
        $this->recreatingTheTables(function (Migration1793099454AddContentLayoutRevisionTables $migration): void {
            $migration->update($this->connection);

            $column = TableHelper::getColumnOfTable($this->connection, 'content_layout_revision', 'root_associations');
            static::assertTrue($column->isNotNull);
            static::assertNull($column->defaultValue);

            $clause = $this->connection->fetchOne(
                'SELECT `check`.`CHECK_CLAUSE`
                    FROM information_schema.TABLE_CONSTRAINTS `constraint`
                    INNER JOIN information_schema.CHECK_CONSTRAINTS `check`
                        ON `check`.`CONSTRAINT_SCHEMA` = `constraint`.`CONSTRAINT_SCHEMA` AND `check`.`CONSTRAINT_NAME` = `constraint`.`CONSTRAINT_NAME`
                    WHERE `constraint`.`TABLE_SCHEMA` = DATABASE() AND `constraint`.`TABLE_NAME` = \'content_layout_revision\'
                        AND `constraint`.`CONSTRAINT_TYPE` = \'CHECK\' AND `constraint`.`CONSTRAINT_NAME` = \'json.content_layout_revision.root_associations\'',
            );

            static::assertIsString($clause);
            static::assertMatchesRegularExpression('/^json_valid\(`root_associations`\)$/i', $clause);
        });
    }

    public function testARevisionWithoutRootAssociationsCannotBeInserted(): void
    {
        $this->recreatingTheTables(function (Migration1793099454AddContentLayoutRevisionTables $migration): void {
            $migration->update($this->connection);

            $this->expectException(NotNullConstraintViolationException::class);

            $this->connection->executeStatement(
                'INSERT INTO `content_layout_revision` (`id`, `content_layout_id`, `layout`, `created_at`)
                    VALUES (:id, :layoutId, \'{}\', NOW(3))',
                ['id' => Uuid::randomBytes(), 'layoutId' => Uuid::randomBytes()],
            );
        });
    }

    public function testRevisionsAndDraftsAreDeletedWithTheirLayout(): void
    {
        $this->recreatingTheTables(function (Migration1793099454AddContentLayoutRevisionTables $migration): void {
            $migration->update($this->connection);

            $keys = $this->connection->fetchAllAssociative(
                'SELECT `usage`.`CONSTRAINT_NAME` AS `name`, `usage`.`COLUMN_NAME` AS `column`, `rule`.`DELETE_RULE` AS `onDelete`
                    FROM information_schema.KEY_COLUMN_USAGE `usage`
                    INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS `rule`
                        ON `rule`.`CONSTRAINT_SCHEMA` = `usage`.`CONSTRAINT_SCHEMA` AND `rule`.`CONSTRAINT_NAME` = `usage`.`CONSTRAINT_NAME`
                    WHERE `usage`.`CONSTRAINT_SCHEMA` = DATABASE() AND `usage`.`REFERENCED_TABLE_NAME` = \'content_layout\'
                        AND `usage`.`TABLE_NAME` IN (\'content_layout_revision\', \'content_layout_draft\')
                    ORDER BY `usage`.`CONSTRAINT_NAME`',
            );

            static::assertSame([
                ['name' => 'fk.content_layout_draft.content_layout_id', 'column' => 'content_layout_id', 'onDelete' => 'CASCADE'],
                ['name' => 'fk.content_layout_revision.content_layout_id', 'column' => 'content_layout_id', 'onDelete' => 'CASCADE'],
            ], $keys);
        });
    }

    public function testEachAuthorKeyIsAttachedToItsColumnAndSetToNullWhenTheUserIsDeleted(): void
    {
        $this->recreatingTheTables(function (Migration1793099454AddContentLayoutRevisionTables $migration): void {
            $migration->update($this->connection);

            $keys = $this->connection->fetchAllAssociative(
                'SELECT `usage`.`CONSTRAINT_NAME` AS `name`, `usage`.`COLUMN_NAME` AS `column`, `rule`.`DELETE_RULE` AS `onDelete`
                    FROM information_schema.KEY_COLUMN_USAGE `usage`
                    INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS `rule`
                        ON `rule`.`CONSTRAINT_SCHEMA` = `usage`.`CONSTRAINT_SCHEMA` AND `rule`.`CONSTRAINT_NAME` = `usage`.`CONSTRAINT_NAME`
                    WHERE `usage`.`CONSTRAINT_SCHEMA` = DATABASE() AND `usage`.`REFERENCED_TABLE_NAME` = \'user\'
                        AND `usage`.`TABLE_NAME` IN (\'content_layout_revision\', \'content_layout_draft\')
                    ORDER BY `usage`.`CONSTRAINT_NAME`',
            );

            static::assertSame([
                ['name' => 'fk.content_layout_draft.created_by_id', 'column' => 'created_by_id', 'onDelete' => 'SET NULL'],
                ['name' => 'fk.content_layout_revision.created_by_id', 'column' => 'created_by_id', 'onDelete' => 'SET NULL'],
                ['name' => 'fk.content_layout_revision.published_by_id', 'column' => 'published_by_id', 'onDelete' => 'SET NULL'],
            ], $keys);
        });
    }

    /**
     * @param \Closure(Migration1793099454AddContentLayoutRevisionTables): void $test
     */
    private function recreatingTheTables(\Closure $test): void
    {
        $migration = new Migration1793099454AddContentLayoutRevisionTables();

        try {
            foreach (array_keys(self::TABLES) as $table) {
                $this->connection->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
            }

            $test($migration);
        } finally {
            $migration->update($this->connection);
        }
    }
}
