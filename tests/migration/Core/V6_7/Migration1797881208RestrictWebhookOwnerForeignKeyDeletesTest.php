<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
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

    /**
     * @var list<string>
     */
    private array $webhookIds = [];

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
        $this->connection->executeStatement(
            'DELETE FROM `webhook` WHERE `id` IN (:ids)',
            ['ids' => $this->webhookIds],
            ['ids' => ArrayParameterType::BINARY]
        );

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

    public function testDeletesOnlyWebhooksWhoseOwnerNoLongerExists(): void
    {
        $userId = $this->connection->fetchOne('SELECT `id` FROM `user` LIMIT 1');
        static::assertIsString($userId);

        $this->connection->executeStatement('ALTER TABLE `webhook` DROP FOREIGN KEY `fk.webhook.owner_user_id`');
        $this->connection->executeStatement('ALTER TABLE `webhook` DROP FOREIGN KEY `fk.webhook.owner_integration_id`');

        $this->insertWebhook('missing user', ownerUserId: Uuid::randomBytes());
        $this->insertWebhook('missing integration', ownerIntegrationId: Uuid::randomBytes());
        $this->insertWebhook('existing user', ownerUserId: $userId);
        $this->insertWebhook('no owner');

        (new Migration1797881208RestrictWebhookOwnerForeignKeyDeletes())->update($this->connection);

        static::assertSame(
            ['existing user', 'no owner'],
            $this->connection->fetchFirstColumn(
                'SELECT `name` FROM `webhook` WHERE `id` IN (:ids) ORDER BY `name`',
                ['ids' => $this->webhookIds],
                ['ids' => ArrayParameterType::BINARY]
            )
        );
        static::assertSame(array_fill_keys(self::FOREIGN_KEYS, ['RESTRICT', 'CASCADE']), $this->fetchWebhookOwnerForeignKeyRules());
    }

    private function insertWebhook(string $name, ?string $ownerUserId = null, ?string $ownerIntegrationId = null): void
    {
        $id = Uuid::randomBytes();
        $this->webhookIds[] = $id;

        $this->connection->insert('webhook', [
            'id' => $id,
            'name' => $name,
            'event_name' => 'product.written',
            'url' => 'https://example.com/webhook',
            'owner_user_id' => $ownerUserId,
            'owner_integration_id' => $ownerIntegrationId,
            'created_at' => (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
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
