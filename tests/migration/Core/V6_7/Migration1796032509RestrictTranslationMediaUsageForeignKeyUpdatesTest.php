<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\IndexerQueuer;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Migration\V6_7\Migration1794315371AddSlotConfigMediaUsageTables;
use Shopware\Core\Migration\V6_7\Migration1796032509RestrictTranslationMediaUsageForeignKeyUpdates;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(Migration1796032509RestrictTranslationMediaUsageForeignKeyUpdates::class)]
class Migration1796032509RestrictTranslationMediaUsageForeignKeyUpdatesTest extends TestCase
{
    private const TABLES = [
        'category_translation_media_usage',
        'product_translation_media_usage',
        'landing_page_translation_media_usage',
    ];

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();

        foreach (self::TABLES as $table) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
        }

        // recreates the tables with the nested `ON UPDATE CASCADE` this migration removes
        (new Migration1794315371AddSlotConfigMediaUsageTables())->update($this->connection);
    }

    protected function tearDown(): void
    {
        (new Migration1796032509RestrictTranslationMediaUsageForeignKeyUpdates())->update($this->connection);
        (new IndexerQueuer($this->connection))->finishIndexer([
            'cms_page_media_usage.indexer',
            ...array_map(static fn (string $table): string => $table . '.indexer', self::TABLES),
        ]);
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1796032509, (new Migration1796032509RestrictTranslationMediaUsageForeignKeyUpdates())->getCreationTimestamp());
    }

    public function testRestrictsUpdatesOfTheTranslationForeignKeyAndIsIdempotent(): void
    {
        static::assertSame(array_fill_keys(self::TABLES, ['CASCADE', 'CASCADE']), $this->fetchTranslationForeignKeyRules());

        $migration = new Migration1796032509RestrictTranslationMediaUsageForeignKeyUpdates();
        $migration->update($this->connection);
        $migration->update($this->connection);

        static::assertSame(array_fill_keys(self::TABLES, ['CASCADE', 'RESTRICT']), $this->fetchTranslationForeignKeyRules());
    }

    public function testAddsTheForeignKeyWhenAnInterruptedRunDroppedIt(): void
    {
        $this->connection->executeStatement('ALTER TABLE `product_translation_media_usage` DROP FOREIGN KEY `fk.product_translation_media_usage.translation`');

        (new Migration1796032509RestrictTranslationMediaUsageForeignKeyUpdates())->update($this->connection);

        static::assertSame(array_fill_keys(self::TABLES, ['CASCADE', 'RESTRICT']), $this->fetchTranslationForeignKeyRules());
    }

    /**
     * @return array<string, array{string, string}> table => [delete rule, update rule]
     */
    private function fetchTranslationForeignKeyRules(): array
    {
        $rules = [];

        foreach (self::TABLES as $table) {
            $rule = $this->connection->fetchAssociative(
                'SELECT DELETE_RULE, UPDATE_RULE
                 FROM information_schema.REFERENTIAL_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = :table AND CONSTRAINT_NAME = :foreignKey',
                ['table' => $table, 'foreignKey' => 'fk.' . $table . '.translation']
            );
            static::assertIsArray($rule, $table);

            $rules[$table] = [$rule['DELETE_RULE'], $rule['UPDATE_RULE']];
        }

        return $rules;
    }
}
