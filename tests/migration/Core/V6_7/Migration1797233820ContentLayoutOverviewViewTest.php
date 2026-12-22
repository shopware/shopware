<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Util\Database\Column;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Migration\V6_7\Migration1797233820ContentLayoutOverviewView;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1797233820ContentLayoutOverviewView::class)]
class Migration1797233820ContentLayoutOverviewViewTest extends TestCase
{
    private const TABLE = 'content_layout_overview_view';

    private Connection $connection;

    private Migration1797233820ContentLayoutOverviewView $migration;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
        $this->migration = new Migration1797233820ContentLayoutOverviewView();

        $this->connection->executeStatement('DROP TABLE IF EXISTS `' . self::TABLE . '`');
    }

    protected function tearDown(): void
    {
        $this->migration->update($this->connection);
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1797233820, $this->migration->getCreationTimestamp());
    }

    public function testUpdateCreatesTheTableOnEveryRun(): void
    {
        $this->migration->update($this->connection);
        $this->migration->update($this->connection);

        static::assertSame(
            ['id', 'name', 'shared', 'state', 'created_by_id', 'created_at', 'updated_at'],
            array_map(static fn (Column $column): string => $column->name, TableHelper::getTable($this->connection, self::TABLE)->columns),
        );
    }

    public function testAViewIsDeletedWithTheUserWhoCreatedIt(): void
    {
        $this->migration->update($this->connection);

        $keys = $this->connection->fetchAllAssociative(
            'SELECT `usage`.`CONSTRAINT_NAME` AS `name`, `usage`.`COLUMN_NAME` AS `column`, `rule`.`DELETE_RULE` AS `onDelete`
                FROM information_schema.KEY_COLUMN_USAGE `usage`
                INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS `rule`
                    ON `rule`.`CONSTRAINT_SCHEMA` = `usage`.`CONSTRAINT_SCHEMA` AND `rule`.`CONSTRAINT_NAME` = `usage`.`CONSTRAINT_NAME`
                WHERE `usage`.`CONSTRAINT_SCHEMA` = DATABASE() AND `usage`.`REFERENCED_TABLE_NAME` = \'user\'
                    AND `usage`.`TABLE_NAME` = :table',
            ['table' => self::TABLE],
        );

        static::assertSame([
            ['name' => 'fk.content_layout_overview_view.created_by_id', 'column' => 'created_by_id', 'onDelete' => 'CASCADE'],
        ], $keys);
    }

    public function testTheStateMustBeValidJson(): void
    {
        $this->migration->update($this->connection);

        $clause = $this->connection->fetchOne(
            'SELECT `check`.`CHECK_CLAUSE`
                FROM information_schema.TABLE_CONSTRAINTS `constraint`
                INNER JOIN information_schema.CHECK_CONSTRAINTS `check`
                    ON `check`.`CONSTRAINT_SCHEMA` = `constraint`.`CONSTRAINT_SCHEMA` AND `check`.`CONSTRAINT_NAME` = `constraint`.`CONSTRAINT_NAME`
                WHERE `constraint`.`TABLE_SCHEMA` = DATABASE() AND `constraint`.`TABLE_NAME` = :table
                    AND `constraint`.`CONSTRAINT_TYPE` = \'CHECK\' AND `constraint`.`CONSTRAINT_NAME` = \'json.content_layout_overview_view.state\'',
            ['table' => self::TABLE],
        );

        static::assertIsString($clause);
        static::assertMatchesRegularExpression('/^json_valid\(`state`\)$/i', $clause);
    }
}
