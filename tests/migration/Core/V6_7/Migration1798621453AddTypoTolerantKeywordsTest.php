<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1798621453AddTypoTolerantKeywords;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(Migration1798621453AddTypoTolerantKeywords::class)]
class Migration1798621453AddTypoTolerantKeywordsTest extends TestCase
{
    private const KEYWORDS = ['migrationword', 'migration route 66 guide', 'MIGRATION10001', 'migration3-kabel'];

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();

        foreach (['typo_tolerant_keyword', 'typo_tolerant_reversed'] as $index) {
            if (TableHelper::indexExists($this->connection, 'product_keyword_dictionary', 'idx.product_keyword_dictionary.' . $index)) {
                $this->connection->executeStatement('DROP INDEX `idx.product_keyword_dictionary.' . $index . '` ON `product_keyword_dictionary`');
            }
        }
        if (TableHelper::columnExists($this->connection, 'product_keyword_dictionary', 'typo_tolerant')) {
            $this->connection->executeStatement('ALTER TABLE `product_keyword_dictionary` DROP COLUMN `typo_tolerant`');
        }

        foreach (self::KEYWORDS as $keyword) {
            $this->connection->insert('product_keyword_dictionary', [
                'id' => Uuid::randomBytes(),
                'language_id' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM),
                'keyword' => $keyword,
            ]);
        }
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement(
            'DELETE FROM `product_keyword_dictionary` WHERE `keyword` IN (:keywords)',
            ['keywords' => self::KEYWORDS],
            ['keywords' => ArrayParameterType::STRING]
        );

        (new Migration1798621453AddTypoTolerantKeywords())->update($this->connection);
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1798621453, (new Migration1798621453AddTypoTolerantKeywords())->getCreationTimestamp());
    }

    public function testMarksAllKeywordsExceptSingleWordsWithADigitAsTypoTolerant(): void
    {
        (new Migration1798621453AddTypoTolerantKeywords())->update($this->connection);

        static::assertEquals(
            ['migrationword' => 1, 'migration route 66 guide' => 1, 'MIGRATION10001' => 0, 'migration3-kabel' => 0],
            $this->connection->fetchAllKeyValue(
                'SELECT `keyword`, `typo_tolerant` FROM `product_keyword_dictionary` WHERE `keyword` IN (:keywords)',
                ['keywords' => self::KEYWORDS],
                ['keywords' => ArrayParameterType::STRING]
            )
        );
    }

    public function testCreatesTheIndexesIdempotently(): void
    {
        $migration = new Migration1798621453AddTypoTolerantKeywords();
        $migration->update($this->connection);
        $migration->update($this->connection);

        static::assertSame(
            [
                'idx.product_keyword_dictionary.typo_tolerant_keyword' => 'language_id,typo_tolerant,keyword',
                'idx.product_keyword_dictionary.typo_tolerant_reversed' => 'language_id,typo_tolerant,reversed',
            ],
            $this->connection->fetchAllKeyValue(
                'SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)
                 FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'product_keyword_dictionary\' AND INDEX_NAME LIKE \'%.typo_tolerant%\'
                 GROUP BY INDEX_NAME
                 ORDER BY INDEX_NAME'
            )
        );
    }
}
