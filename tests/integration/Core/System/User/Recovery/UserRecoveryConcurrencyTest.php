<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\System\User\Recovery;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\User\Recovery\UserRecoveryStorage;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\Process\Process;

/**
 * Exercises the storage against a competing connection, which an in-process test cannot do.
 *
 * @internal
 */
#[Package('fundamentals@framework')]
class UserRecoveryConcurrencyTest extends TestCase
{
    use KernelTestBehaviour;

    public function testOverlappingIssuanceLeavesExactlyTheLastTokenValid(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $storage = static::getContainer()->get(UserRecoveryStorage::class);
        $userId = $this->createUser($connection);

        $writer = $this->createWorker('issue', $userId, 'second-token');

        try {
            $first = $connection->transactional(function () use ($writer, $storage, $userId) {
                $first = $storage->issueToken($userId, 'first-token');
                // The second connection blocks on the account lock until this transaction commits.
                $this->waitForWorkerToStartOperation($writer);

                return $first;
            });

            static::assertSame(0, $writer->wait(), $writer->getErrorOutput());
            static::assertNotNull($first);

            $second = $storage->findRecovery('second-token');
            static::assertNotNull($second, 'The competing issuance did not win.');
            static::assertNotSame($first->getRecoveryId(), $second->getRecoveryId());
            static::assertSame("ready\n" . $second->getRecoveryId() . "\n", $writer->getOutput());

            // One row per account: the earlier token cannot be used to send or redeem anything.
            static::assertNull($storage->findRecovery('first-token'));
        } finally {
            $writer->stop(0.1);
            $connection->delete('user', ['id' => Uuid::fromHexToBytes($userId)]);
        }
    }

    public function testTwoConnectionsRedeemingTheSameTokenProduceOneWinner(): void
    {
        $connection = static::getContainer()->get(Connection::class);
        $storage = static::getContainer()->get(UserRecoveryStorage::class);
        $userId = $this->createUser($connection);

        static::assertNotNull($storage->issueToken($userId, 'shared-token'));

        $consumer = $this->createWorker('claim', $userId, 'shared-token');

        try {
            $connection->transactional(function () use ($consumer, $storage): void {
                static::assertTrue($storage->claim('shared-token', static function (): void {}));
                // The other connection waits on the row lock this transaction holds.
                $this->waitForWorkerToStartOperation($consumer);
            });

            static::assertSame(0, $consumer->wait(), $consumer->getErrorOutput());
            static::assertSame("ready\nalready claimed\n", $consumer->getOutput());
            static::assertNull($storage->findRecovery('shared-token'));
        } finally {
            $consumer->stop(0.1);
            $connection->delete('user', ['id' => Uuid::fromHexToBytes($userId)]);
        }
    }

    private function createUser(Connection $connection): string
    {
        $userId = Uuid::randomHex();

        $connection->insert('user', [
            'id' => Uuid::fromHexToBytes($userId),
            'locale_id' => $connection->fetchOne(
                'SELECT locale_id FROM language WHERE id = ?',
                [Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)]
            ),
            'first_name' => 'Recovery',
            'last_name' => 'Test',
            'username' => $userId,
            'email' => $userId . '@example.test',
            'password' => TestDefaults::HASHED_PASSWORD,
            'active' => 1,
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        return $userId;
    }

    private function createWorker(string $operation, string $userId, string $token): Process
    {
        return new Process(
            [\PHP_BINARY, '-d', 'display_errors=stderr', __DIR__ . '/fixtures/storage-worker.php', $operation, $userId, $token],
            static::getKernel()->getProjectDir(),
            ['APP_ENV' => 'test', 'DATABASE_URL' => $_SERVER['DATABASE_URL']],
            timeout: 20,
        );
    }

    private function waitForWorkerToStartOperation(Process $worker): void
    {
        $worker->start();
        $ready = $worker->waitUntil(static fn (string $type, string $data): bool => $type === Process::OUT && str_contains($data, "ready\n"));
        static::assertTrue($ready, $worker->getErrorOutput());
    }
}
