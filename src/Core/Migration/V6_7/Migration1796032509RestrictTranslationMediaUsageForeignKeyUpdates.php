<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * MySQL 9.7 rejects a nested `ON UPDATE CASCADE` with a foreign key violation as soon as the first
 * cascade updates more than one row, even when the nested table is empty. The translation media usage
 * tables were the only nested update cascade in the schema, so changing a language id, like the
 * installer does when it makes German the system language, failed for shops with more than one
 * product, category or landing page translation.
 *
 * @internal
 */
#[Package('discovery')]
class Migration1796032509RestrictTranslationMediaUsageForeignKeyUpdates extends MigrationStep
{
    /**
     * translation table => entity the translation belongs to
     */
    private const OVERRIDES = [
        'category_translation' => 'category',
        'product_translation' => 'product',
        'landing_page_translation' => 'landing_page',
    ];

    public function getCreationTimestamp(): int
    {
        return 1796032509;
    }

    public function update(Connection $connection): void
    {
        foreach (self::OVERRIDES as $translation => $entity) {
            $table = $translation . '_media_usage';
            $foreignKey = 'fk.' . $table . '.translation';

            $updateRule = $connection->fetchOne(
                'SELECT UPDATE_RULE
                 FROM information_schema.REFERENTIAL_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = :table AND CONSTRAINT_NAME = :foreignKey',
                ['table' => $table, 'foreignKey' => $foreignKey]
            );

            if ($updateRule === 'RESTRICT') {
                continue;
            }

            // two statements, MariaDB keeps a stale foreign key entry when one statement drops and re-adds the same name.
            // DDL commits implicitly, so a re-run after an interruption between them finds no foreign key and adds it.
            $this->dropForeignKeyIfExists($connection, $table, $foreignKey);

            $connection->executeStatement(\sprintf('
                ALTER TABLE `%1$s`
                    ADD CONSTRAINT `%2$s` FOREIGN KEY (`%4$s_id`, `%4$s_version_id`, `language_id`)
                        REFERENCES `%3$s` (`%4$s_id`, `%4$s_version_id`, `language_id`) ON DELETE CASCADE ON UPDATE RESTRICT
            ', $table, $foreignKey, $translation, $entity));
        }
    }
}
