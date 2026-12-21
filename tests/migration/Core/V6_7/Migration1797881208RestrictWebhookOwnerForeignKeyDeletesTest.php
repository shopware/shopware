<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Migration\V6_7\Migration1797881208RestrictWebhookOwnerForeignKeyDeletes;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1797881208RestrictWebhookOwnerForeignKeyDeletes::class)]
class Migration1797881208RestrictWebhookOwnerForeignKeyDeletesTest extends TestCase
{
    private const FOREIGN_KEYS = [
        'fk.webhook.owner_user_id',
        'fk.webhook.owner_integration_id',
    ];

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();

        $this->connection->executeStatement('ALTER TABLE `webhook` DROP FOREIGN KEY `fk.webhook.owner_user_id`');
        $this->connection->executeStatement(
            'ALTER TABLE `webhook` ADD CONSTRAINT `fk.webhook.owner_user_id` FOREIGN KEY (`owner_user_id`) REFERENCES `user` (`id`) ON DELETE CASCADE ON UPDATE CASCADE'
        );

        $this->connection->executeStatement('ALTER TABLE `webhook` DROP FOREIGN KEY `fk.webhook.owner_integration_id`');
        $this->connection->executeStatement(
            'ALTER TABLE `webhook` ADD CONSTRAINT `fk.webhook.owner_integration_id` FOREIGN KEY (`owner_integration_id`) REFERENCES `integration` (`id`) ON DELETE CASCADE ON UPDATE CASCADE'
        );
    }

    protected function tearDown(): void
    {
        (new Migration1797881208RestrictWebhookOwnerForeignKeyDeletes())->update($this->connection);
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1797881208, (new Migration1797881208RestrictWebhookOwnerForeignKeyDeletes())->getCreationTimestamp());
    }

    public function testRestrictsDeletesOfWebhookOwnerForeignKeysAndIsIdempotent(): void
    {
        static::assertSame(array_fill_keys(self::FOREIGN_KEYS, ['CASCADE', 'CASCADE']), $this->fetchWebhookOwnerForeignKeyRules());

        $migration = new Migration1797881208RestrictWebhookOwnerForeignKeyDeletes();
        $migration->update($this->connection);
        $migration->update($this->connection);

        static::assertSame(array_fill_keys(self::FOREIGN_KEYS, ['RESTRICT', 'CASCADE']), $this->fetchWebhookOwnerForeignKeyRules());
    }

    public function testAddsForeignKeysWhenAnInterruptedRunDroppedThem(): void
    {
        $this->connection->executeStatement('ALTER TABLE `webhook` DROP FOREIGN KEY `fk.webhook.owner_user_id`');

        (new Migration1797881208RestrictWebhookOwnerForeignKeyDeletes())->update($this->connection);

        static::assertSame(array_fill_keys(self::FOREIGN_KEYS, ['RESTRICT', 'CASCADE']), $this->fetchWebhookOwnerForeignKeyRules());
    }

    /**
     * @return array<string, array{string, string}> foreign key name => [delete rule, update rule]
     */
    private function fetchWebhookOwnerForeignKeyRules(): array
    {
        $rules = [];

        foreach (self::FOREIGN_KEYS as $foreignKey) {
            $rule = $this->connection->fetchAssociative(
                'SELECT DELETE_RULE, UPDATE_RULE
                 FROM information_schema.REFERENTIAL_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = :table AND CONSTRAINT_NAME = :foreignKey',
                ['table' => 'webhook', 'foreignKey' => $foreignKey]
            );
            static::assertIsArray($rule, $foreignKey);

            $rules[$foreignKey] = [$rule['DELETE_RULE'], $rule['UPDATE_RULE']];
        }

        return $rules;
    }
}
