<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1796311462SetLanguageActiveDefault;
use Shopware\Core\System\Language\LanguageDefinition;

/**
 * @internal
 */
#[Package('fundamentals@discovery')]
#[CoversClass(Migration1796311462SetLanguageActiveDefault::class)]
class Migration1796311462SetLanguageActiveDefaultTest extends TestCase
{
    private Connection $connection;

    private string $existingLanguageId;

    private string $newLanguageId;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
        $this->existingLanguageId = Uuid::randomBytes();
        $this->newLanguageId = Uuid::randomBytes();
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement(
            'DELETE FROM `language` WHERE `id` IN (:existingId, :newId)',
            ['existingId' => $this->existingLanguageId, 'newId' => $this->newLanguageId]
        );
        (new Migration1796311462SetLanguageActiveDefault())->update($this->connection);
    }

    public function testMigrationChangesDefaultForNewRowsOnly(): void
    {
        $localeId = $this->connection->fetchOne(
            'SELECT `locale_id` FROM `language` WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)]
        );
        static::assertIsString($localeId);

        $language = [
            'name' => 'Migration test language',
            'locale_id' => $localeId,
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ];

        $this->connection->executeStatement('ALTER TABLE `language` ALTER COLUMN `active` SET DEFAULT 0');
        $this->connection->insert(LanguageDefinition::ENTITY_NAME, ['id' => $this->existingLanguageId] + $language);

        $migration = new Migration1796311462SetLanguageActiveDefault();
        $migration->update($this->connection);
        $migration->update($this->connection);

        $column = $this->connection->createSchemaManager()->introspectTableByUnquotedName(LanguageDefinition::ENTITY_NAME)->getColumn('active');
        static::assertTrue($column->getNotnull());
        static::assertSame('1', (string) $column->getDefault());

        $this->connection->insert(LanguageDefinition::ENTITY_NAME, ['id' => $this->newLanguageId] + $language);

        static::assertSame('0', $this->connection->fetchOne(
            'SELECT `active` FROM `language` WHERE `id` = :id',
            ['id' => $this->existingLanguageId]
        ));
        static::assertSame('1', $this->connection->fetchOne(
            'SELECT `active` FROM `language` WHERE `id` = :id',
            ['id' => $this->newLanguageId]
        ));
    }
}
