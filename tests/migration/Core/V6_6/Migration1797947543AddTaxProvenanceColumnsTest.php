<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_6;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Migration\V6_6\Migration1797947543AddTaxProvenanceColumns;
use Shopware\Core\Migration\V6_6\Migration1797947544BackfillTaxTechnicalName;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(Migration1797947543AddTaxProvenanceColumns::class)]
class Migration1797947543AddTaxProvenanceColumnsTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
    }

    protected function tearDown(): void
    {
        (new Migration1797947543AddTaxProvenanceColumns())->update($this->connection);
        (new Migration1797947544BackfillTaxTechnicalName())->update($this->connection);
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1797947543, (new Migration1797947543AddTaxProvenanceColumns())->getCreationTimestamp());
    }

    public function testMigrationAddsColumnsAndIndexAndIsIdempotent(): void
    {
        // DDL statements commit implicitly, so this test cannot run inside the rollback transaction.
        $this->dropProvenanceSchema();

        $migration = new Migration1797947543AddTaxProvenanceColumns();
        $migration->update($this->connection);
        $migration->update($this->connection);

        $this->assertColumn('tax', 'technical_name', 'varchar(255)');
        $this->assertColumn('tax_rule', 'shipped_tax_rate', 'double(10,3)');
        $this->assertColumn('tax_rule', 'shipped_at', 'datetime(3)');
        $this->assertColumn('tax_rule', 'shipped_reviewed_at', 'datetime(3)');
        static::assertTrue(TableHelper::indexSpansColumns($this->connection, 'tax', 'uniq.tax.technical_name', ['technical_name']));
        static::assertSame('UNIQUE', TableHelper::getIndexOfTable($this->connection, 'tax', 'uniq.tax.technical_name')->type);
    }

    private function dropProvenanceSchema(): void
    {
        $this->connection->executeStatement('ALTER TABLE `tax` DROP INDEX `uniq.tax.technical_name`');
        $this->connection->executeStatement('ALTER TABLE `tax` DROP COLUMN `technical_name`');
        $this->connection->executeStatement('ALTER TABLE `tax_rule` DROP COLUMN `shipped_tax_rate`, DROP COLUMN `shipped_at`, DROP COLUMN `shipped_reviewed_at`');
    }

    private function assertColumn(string $table, string $column, string $type): void
    {
        $row = $this->connection->fetchAssociative('SHOW COLUMNS FROM `' . $table . '` WHERE `Field` = :column', ['column' => $column]);

        static::assertIsArray($row);
        static::assertSame($type, strtolower((string) $row['Type']));
        static::assertSame('YES', $row['Null']);
    }
}
