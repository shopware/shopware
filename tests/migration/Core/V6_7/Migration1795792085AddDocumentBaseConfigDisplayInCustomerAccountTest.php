<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\DocumentV2\Aggregate\DocumentBaseConfig\DocumentBaseConfigDefinition;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1795792085AddDocumentBaseConfigDisplayInCustomerAccount;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(Migration1795792085AddDocumentBaseConfigDisplayInCustomerAccount::class)]
class Migration1795792085AddDocumentBaseConfigDisplayInCustomerAccountTest extends TestCase
{
    private Connection $connection;

    /**
     * @var list<string>
     */
    private array $documentBaseConfigIds = [];

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
    }

    protected function tearDown(): void
    {
        if ($this->documentBaseConfigIds === []) {
            return;
        }

        $this->connection->executeStatement(
            'DELETE FROM `document_base_config` WHERE `id` IN (:ids)',
            ['ids' => array_map(Uuid::fromHexToBytes(...), $this->documentBaseConfigIds)],
            ['ids' => ArrayParameterType::BINARY],
        );
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(
            1795792085,
            (new Migration1795792085AddDocumentBaseConfigDisplayInCustomerAccount())->getCreationTimestamp()
        );
    }

    public function testMigrationAddsNullableColumn(): void
    {
        $this->rollback();

        static::assertFalse($this->columnExists());

        $migration = new Migration1795792085AddDocumentBaseConfigDisplayInCustomerAccount();
        $migration->update($this->connection);
        $migration->update($this->connection);

        static::assertTrue($this->columnExists());

        $column = $this->connection
            ->createSchemaManager()
            ->introspectTableByUnquotedName(DocumentBaseConfigDefinition::ENTITY_NAME)
            ->getColumn('display_in_customer_account');

        static::assertFalse($column->getNotnull());
    }

    /**
     * @return iterable<string, array{config: ?string, expected: ?int}>
     */
    public static function backfillProvider(): iterable
    {
        yield 'copies an enabled flag' => ['config' => '{"displayInCustomerAccount": true}', 'expected' => 1];
        yield 'copies a disabled flag' => ['config' => '{"displayInCustomerAccount": false}', 'expected' => 0];
        yield 'leaves the column empty when the key is missing' => ['config' => '{"displayHeader": true}', 'expected' => null];
        yield 'leaves the column empty for a non-boolean value' => ['config' => '{"displayInCustomerAccount": "1"}', 'expected' => null];
        yield 'leaves the column empty without a config' => ['config' => null, 'expected' => null];
    }

    #[DataProvider('backfillProvider')]
    public function testMigrationBackfillsColumnFromJsonConfig(?string $config, ?int $expected): void
    {
        $this->rollback();

        $id = Uuid::randomHex();
        $this->documentBaseConfigIds = [$id];

        $this->connection->executeStatement(
            'INSERT INTO `document_base_config`
                (`id`, `document_type_id`, `name`, `global`, `config`, `created_at`)
             VALUES
                (:id, :documentTypeId, :name, 0, :config, NOW())',
            [
                'id' => Uuid::fromHexToBytes($id),
                'documentTypeId' => $this->fetchDocumentTypeId('invoice'),
                'name' => 'test-' . $id,
                'config' => $config,
            ],
        );

        $migration = new Migration1795792085AddDocumentBaseConfigDisplayInCustomerAccount();
        $migration->update($this->connection);
        $migration->update($this->connection);

        $value = $this->connection->fetchOne(
            'SELECT `display_in_customer_account` FROM `document_base_config` WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes($id)],
        );

        static::assertSame($expected, $value === null ? null : (int) $value);
    }

    private function fetchDocumentTypeId(string $technicalName): string
    {
        $documentTypeId = $this->connection->fetchOne(
            'SELECT `id` FROM `document_type` WHERE `technical_name` = :technicalName LIMIT 1',
            ['technicalName' => $technicalName],
        );
        static::assertIsString($documentTypeId);

        return $documentTypeId;
    }

    private function columnExists(): bool
    {
        return TableHelper::columnExists($this->connection, DocumentBaseConfigDefinition::ENTITY_NAME, 'display_in_customer_account');
    }

    private function rollback(): void
    {
        if (!$this->columnExists()) {
            return;
        }

        $this->connection->executeStatement('ALTER TABLE `document_base_config` DROP COLUMN `display_in_customer_account`');
    }
}
