<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_6;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_6\Migration1795503003AddUserRecoveryTokenVerifier;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1795503003AddUserRecoveryTokenVerifier::class)]
class Migration1795503003AddUserRecoveryTokenVerifierTest extends TestCase
{
    /**
     * DDL survives the test transaction. Restore the fully migrated shape rather than this migration's
     * own result, so that the state left behind does not depend on which migration test ran last.
     */
    protected function tearDown(): void
    {
        $connection = KernelLifecycleManager::getConnection();
        $connection->executeStatement('DELETE FROM `user_recovery`');

        if (!$this->columnExists($connection, 'token_verifier')) {
            $connection->executeStatement('ALTER TABLE `user_recovery` ADD COLUMN `token_verifier` BINARY(32) NULL');
        }

        if ($this->columnExists($connection, 'hash')) {
            $connection->executeStatement('ALTER TABLE `user_recovery` MODIFY COLUMN `hash` VARCHAR(255) NOT NULL DEFAULT \'\'');
        } else {
            $connection->executeStatement('ALTER TABLE `user_recovery` ADD COLUMN `hash` VARCHAR(255) NOT NULL DEFAULT \'\'');
        }
    }

    public function testAddsNullableIndexedVerifier(): void
    {
        $connection = KernelLifecycleManager::getConnection();
        $this->dropVerifierColumn();

        $migration = new Migration1795503003AddUserRecoveryTokenVerifier();
        $migration->update($connection);
        $migration->update($connection);

        $column = $connection->fetchAssociative('SHOW COLUMNS FROM `user_recovery` WHERE Field = :field', ['field' => 'token_verifier']);
        static::assertIsArray($column);
        static::assertSame('binary(32)', $column['Type']);
        static::assertSame('YES', $column['Null']);
        static::assertTrue($this->indexExists($connection, 'idx.user_recovery.token_verifier'));
    }

    public function testTheLegacyHashColumnGetsAnEmptyStringDefault(): void
    {
        $connection = KernelLifecycleManager::getConnection();
        $this->dropVerifierColumn();

        $migration = new Migration1795503003AddUserRecoveryTokenVerifier();
        $migration->update($connection);
        $migration->update($connection);

        $column = $connection->fetchAssociative('SHOW COLUMNS FROM `user_recovery` WHERE Field = :field', ['field' => 'hash']);

        static::assertIsArray($column);
        static::assertSame('NO', $column['Null'], 'The legacy column keeps its NOT NULL contract for older readers.');
        static::assertSame('', $column['Default']);

        $userId = $connection->fetchOne('SELECT id FROM `user` LIMIT 1');
        static::assertIsString($userId);

        $recoveryId = Uuid::randomBytes();
        $connection->insert('user_recovery', [
            'id' => $recoveryId,
            'user_id' => $userId,
            'token_verifier' => hash('sha256', 'a-recovery-token', true),
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        static::assertSame(
            '',
            $connection->fetchOne('SELECT `hash` FROM `user_recovery` WHERE id = :id', ['id' => $recoveryId]),
            'A writer omitting the legacy column must produce an empty string, not a failure.'
        );
    }

    public function testTheUpgradeClearsRowsHoldingAPlaintextToken(): void
    {
        $connection = KernelLifecycleManager::getConnection();
        $this->dropVerifierColumn();

        $userId = $connection->fetchOne('SELECT id FROM `user` LIMIT 1');
        static::assertIsString($userId);

        $connection->executeStatement('DELETE FROM `user_recovery`');
        $connection->insert('user_recovery', [
            'id' => Uuid::randomBytes(),
            'user_id' => $userId,
            'hash' => 'a-plaintext-token',
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        $migration = new Migration1795503003AddUserRecoveryTokenVerifier();
        $migration->update($connection);

        static::assertSame(
            0,
            (int) $connection->fetchOne('SELECT COUNT(*) FROM `user_recovery`'),
            'A row holding a plaintext token survived the upgrade.'
        );

        // Re-running must not wipe recoveries that were issued after the upgrade.
        $connection->insert('user_recovery', [
            'id' => Uuid::randomBytes(),
            'user_id' => $userId,
            'hash' => '',
            'token_verifier' => hash('sha256', 'issued-after-upgrade', true),
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        $migration->update($connection);

        static::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM `user_recovery`'));

        $connection->executeStatement('DELETE FROM `user_recovery`');
    }

    private function dropVerifierColumn(): void
    {
        $connection = KernelLifecycleManager::getConnection();

        if ($this->columnExists($connection, 'token_verifier')) {
            $connection->executeStatement('ALTER TABLE `user_recovery` DROP COLUMN `token_verifier`');
        }

        // The pre-6.7 shape: NOT NULL without a default, so writers had to provide the column.
        $connection->executeStatement('DELETE FROM `user_recovery`');

        if ($this->columnExists($connection, 'hash')) {
            $connection->executeStatement('ALTER TABLE `user_recovery` MODIFY COLUMN `hash` VARCHAR(255) NOT NULL');
        } else {
            $connection->executeStatement('ALTER TABLE `user_recovery` ADD COLUMN `hash` VARCHAR(255) NOT NULL');
        }
    }

    private function columnExists(Connection $connection, string $column): bool
    {
        return (bool) $connection->fetchOne(
            'SHOW COLUMNS FROM `user_recovery` WHERE `Field` = :column',
            ['column' => $column]
        );
    }

    private function indexExists(Connection $connection, string $index): bool
    {
        return (bool) $connection->fetchOne(
            'SHOW INDEXES FROM `user_recovery` WHERE `Key_name` = :index',
            ['index' => $index]
        );
    }
}
