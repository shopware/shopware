<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_8;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_8\Migration1795503100RetireUserRecoveryEntity;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
#[CoversClass(Migration1795503100RetireUserRecoveryEntity::class)]
class Migration1795503100RetireUserRecoveryEntityTest extends TestCase
{
    private const MAIL_TEMPLATE_TYPE = 'user.recovery.request';

    private ?string $originalAvailableEntities = null;

    protected function setUp(): void
    {
        $available = KernelLifecycleManager::getConnection()->fetchOne(
            'SELECT `available_entities` FROM `mail_template_type` WHERE `technical_name` = :name',
            ['name' => self::MAIL_TEMPLATE_TYPE]
        );

        $this->originalAvailableEntities = \is_string($available) ? $available : null;

        $this->givenThePreMigrationSchema();
    }

    /**
     * DDL survives the test transaction, so the shape this migration produces is restored explicitly.
     * Running `update()` here would not be enough: it does not restore the `hash` column a test that
     * already ran the destructive step dropped.
     */
    protected function tearDown(): void
    {
        $connection = KernelLifecycleManager::getConnection();
        $connection->executeStatement('DELETE FROM `user_recovery`');

        if (TableHelper::columnExists($connection, 'user_recovery', 'hash')) {
            $connection->executeStatement('ALTER TABLE `user_recovery` MODIFY COLUMN `hash` VARCHAR(255) NOT NULL DEFAULT \'\'');
        } else {
            $connection->executeStatement('ALTER TABLE `user_recovery` ADD COLUMN `hash` VARCHAR(255) NOT NULL DEFAULT \'\'');
        }

        $connection->executeStatement('ALTER TABLE `user_recovery` MODIFY COLUMN `token_verifier` BINARY(32) NOT NULL');

        $connection->update(
            'mail_template_type',
            ['available_entities' => $this->originalAvailableEntities],
            ['technical_name' => self::MAIL_TEMPLATE_TYPE]
        );
    }

    public function testUpdateRequiresTheVerifierAndLeavesTheLegacyColumnAlone(): void
    {
        $connection = KernelLifecycleManager::getConnection();

        $migration = new Migration1795503100RetireUserRecoveryEntity();
        $migration->update($connection);
        $migration->update($connection);

        $hash = $connection->fetchAssociative('SHOW COLUMNS FROM `user_recovery` WHERE Field = :field', ['field' => 'hash']);
        static::assertIsArray($hash);
        static::assertSame('NO', $hash['Null'], 'The legacy column keeps its 6.7 shape until updateDestructive() drops it.');
        static::assertSame('', $hash['Default'], 'Writers must stay able to omit the legacy column.');

        $verifier = $connection->fetchAssociative('SHOW COLUMNS FROM `user_recovery` WHERE Field = :field', ['field' => 'token_verifier']);
        static::assertIsArray($verifier);
        static::assertSame('NO', $verifier['Null']);
    }

    public function testUpdateDestructiveDropsTheLegacyColumn(): void
    {
        $connection = KernelLifecycleManager::getConnection();

        $migration = new Migration1795503100RetireUserRecoveryEntity();
        $migration->update($connection);
        $migration->updateDestructive($connection);
        $migration->updateDestructive($connection);

        static::assertFalse(TableHelper::columnExists($connection, 'user_recovery', 'hash'));
    }

    public function testUpdateDropsRowsThatHaveNoVerifier(): void
    {
        $connection = KernelLifecycleManager::getConnection();

        $userId = $connection->fetchOne('SELECT id FROM `user` LIMIT 1');
        static::assertIsString($userId);

        $connection->insert('user_recovery', [
            'id' => Uuid::randomBytes(),
            'user_id' => $userId,
            'hash' => 'a-plaintext-token',
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        (new Migration1795503100RetireUserRecoveryEntity())->update($connection);

        static::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM `user_recovery`'));
    }

    public function testUpdateRemovesOnlyTheUserRecoveryMapping(): void
    {
        $connection = KernelLifecycleManager::getConnection();
        $this->givenAvailableEntities(['userRecovery' => 'user_recovery', 'kept' => 'customer']);

        $migration = new Migration1795503100RetireUserRecoveryEntity();
        $migration->update($connection);
        $migration->update($connection);

        static::assertSame(['kept' => 'customer'], $this->currentAvailableEntities());
    }

    public function testUpdateClearsTheColumnWhenTheMappingWasItsOnlyEntry(): void
    {
        $this->givenAvailableEntities(['userRecovery' => 'user_recovery']);

        (new Migration1795503100RetireUserRecoveryEntity())->update(KernelLifecycleManager::getConnection());

        static::assertNull($this->currentAvailableEntities());
    }

    public function testUpdateLeavesMetadataWithoutTheMappingAlone(): void
    {
        $this->givenAvailableEntities(['somethingElse' => 'customer']);

        (new Migration1795503100RetireUserRecoveryEntity())->update(KernelLifecycleManager::getConnection());

        static::assertSame(['somethingElse' => 'customer'], $this->currentAvailableEntities());
    }

    /**
     * @param array<string, string> $entities
     */
    private function givenAvailableEntities(array $entities): void
    {
        KernelLifecycleManager::getConnection()->update(
            'mail_template_type',
            ['available_entities' => json_encode($entities, \JSON_THROW_ON_ERROR)],
            ['technical_name' => self::MAIL_TEMPLATE_TYPE]
        );
    }

    /**
     * @return array<string, string>|null
     */
    private function currentAvailableEntities(): ?array
    {
        $available = KernelLifecycleManager::getConnection()->fetchOne(
            'SELECT `available_entities` FROM `mail_template_type` WHERE `technical_name` = :name',
            ['name' => self::MAIL_TEMPLATE_TYPE]
        );

        if (!\is_string($available) || $available === '') {
            return null;
        }

        return json_decode($available, true, 512, \JSON_THROW_ON_ERROR);
    }

    private function givenThePreMigrationSchema(): void
    {
        $connection = KernelLifecycleManager::getConnection();
        $connection->executeStatement('DELETE FROM `user_recovery`');

        if (TableHelper::columnExists($connection, 'user_recovery', 'hash')) {
            $connection->executeStatement('ALTER TABLE `user_recovery` MODIFY COLUMN `hash` VARCHAR(255) NOT NULL DEFAULT \'\'');
        } else {
            $connection->executeStatement('ALTER TABLE `user_recovery` ADD COLUMN `hash` VARCHAR(255) NOT NULL DEFAULT \'\'');
        }

        $connection->executeStatement('ALTER TABLE `user_recovery` MODIFY COLUMN `token_verifier` BINARY(32) NULL');
    }
}
