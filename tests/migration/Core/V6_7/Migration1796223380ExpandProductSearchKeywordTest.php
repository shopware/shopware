<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Migration\V6_7\Migration1796223380ExpandProductSearchKeyword;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(Migration1796223380ExpandProductSearchKeyword::class)]
class Migration1796223380ExpandProductSearchKeywordTest extends TestCase
{
    public function testUpdatePreservesRowsAndAcceptsLongKeywords(): void
    {
        $connection = KernelLifecycleManager::getConnection();
        $connection->executeStatement('RENAME TABLE `product_search_keyword` TO `product_search_keyword_backup`');

        try {
            $connection->executeStatement('CREATE TABLE `product_search_keyword` LIKE `product_search_keyword_backup`');
            $connection->executeStatement('ALTER TABLE `product_search_keyword` MODIFY COLUMN `keyword` VARCHAR(255) NOT NULL');
            $connection->executeStatement('INSERT INTO `product_search_keyword` (`id`, `version_id`, `language_id`, `product_id`, `product_version_id`, `keyword`, `ranking`, `created_at`) VALUES (?, ?, ?, ?, ?, ?, 1, NOW())', [str_repeat("\x01", 16), str_repeat("\x02", 16), str_repeat("\x03", 16), str_repeat("\x04", 16), str_repeat("\x02", 16), 'existing']);

            $migration = new Migration1796223380ExpandProductSearchKeyword();
            $migration->update($connection);
            $migration->update($connection);

            static::assertSame('existing', $connection->fetchOne('SELECT `keyword` FROM `product_search_keyword`'));
            $keyword = str_repeat('ä', 500);
            $connection->executeStatement('UPDATE `product_search_keyword` SET `keyword` = ?', [$keyword]);
            static::assertSame($keyword, $connection->fetchOne('SELECT `keyword` FROM `product_search_keyword`'));
        } finally {
            $connection->executeStatement('DROP TABLE IF EXISTS `product_search_keyword`');
            $connection->executeStatement('RENAME TABLE `product_search_keyword_backup` TO `product_search_keyword`');
        }
    }
}
