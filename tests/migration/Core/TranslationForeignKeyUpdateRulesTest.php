<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Maintenance\System\Service\ShopConfigurator;

/**
 * @internal
 */
#[Package('framework')]
#[CoversNothing]
class TranslationForeignKeyUpdateRulesTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
    }

    public function testNoForeignKeyCascadesUpdatesFromAColumnThatIsItselfUpdatedByACascade(): void
    {
        $nested = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT CONCAT(child.TABLE_NAME, \': \', child.CONSTRAINT_NAME)
             FROM information_schema.REFERENTIAL_CONSTRAINTS child
             INNER JOIN information_schema.KEY_COLUMN_USAGE child_column
                ON child_column.CONSTRAINT_SCHEMA = child.CONSTRAINT_SCHEMA
                AND child_column.TABLE_NAME = child.TABLE_NAME
                AND child_column.CONSTRAINT_NAME = child.CONSTRAINT_NAME
             INNER JOIN information_schema.KEY_COLUMN_USAGE parent_column
                ON parent_column.TABLE_SCHEMA = child.CONSTRAINT_SCHEMA
                AND parent_column.TABLE_NAME = child.REFERENCED_TABLE_NAME
                AND parent_column.COLUMN_NAME = child_column.REFERENCED_COLUMN_NAME
                AND parent_column.REFERENCED_TABLE_NAME IS NOT NULL
             INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS parent
                ON parent.CONSTRAINT_SCHEMA = parent_column.CONSTRAINT_SCHEMA
                AND parent.TABLE_NAME = parent_column.TABLE_NAME
                AND parent.CONSTRAINT_NAME = parent_column.CONSTRAINT_NAME
             WHERE child.CONSTRAINT_SCHEMA = DATABASE()
                AND child.UPDATE_RULE = \'CASCADE\'
                AND parent.UPDATE_RULE = \'CASCADE\'
             ORDER BY 1'
        );

        static::assertSame(
            [],
            $nested,
            'MySQL 9.7 rejects a nested ON UPDATE CASCADE. Use ON UPDATE RESTRICT for these foreign keys and move their rows by hand where the referenced key changes.'
        );
    }

    public function testEveryTableThatRestrictsLanguageUpdatesIsHandledByTheLanguageSwap(): void
    {
        $restricting = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT kcu.TABLE_NAME
             FROM information_schema.KEY_COLUMN_USAGE kcu
             INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
                ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
                AND rc.TABLE_NAME = kcu.TABLE_NAME
                AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
             WHERE kcu.TABLE_SCHEMA = DATABASE()
                AND kcu.REFERENCED_COLUMN_NAME = \'language_id\'
                AND rc.UPDATE_RULE IN (\'RESTRICT\', \'NO ACTION\')
             ORDER BY 1'
        );

        $handled = ShopConfigurator::TRANSLATION_MEDIA_USAGE_TABLES;
        sort($handled);

        static::assertSame(
            $handled,
            $restricting,
            'A foreign key that restricts updates of a language id blocks changing the system language. Add its table to ShopConfigurator::TRANSLATION_MEDIA_USAGE_TABLES.'
        );
    }
}
