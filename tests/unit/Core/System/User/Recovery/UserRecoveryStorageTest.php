<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\User\Recovery;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Table;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\User\Recovery\UserRecoveryStorage;
use Shopware\Core\System\User\Recovery\UserRecoveryStruct;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
#[CoversClass(UserRecoveryStorage::class)]
class UserRecoveryStorageTest extends TestCase
{
    private const TOKEN = 'the-recovery-token';

    private const NOW = '2026-11-27 10:00:00';

    public function testIssueTokenReplacesOutstandingRecovery(): void
    {
        $userId = Uuid::randomHex();

        $connection = $this->mockConnection();
        $connection
            ->method('fetchAssociative')
            ->willReturnCallback(function (string $sql, array $params) use ($userId): array {
                static::assertSame(Uuid::fromHexToBytes($userId), $params['userId']);

                return [
                    'username' => 'admin',
                    'email' => 'admin@example.com',
                    'first_name' => 'Max',
                    'last_name' => 'Mustermann',
                ];
            });

        $connection
            ->expects($this->once())
            ->method('delete')
            ->with('user_recovery', ['user_id' => Uuid::fromHexToBytes($userId)]);

        $row = null;
        $connection
            ->expects($this->once())
            ->method('insert')
            ->willReturnCallback(function (string $table, array $data) use (&$row): int {
                static::assertSame('user_recovery', $table);
                $row = $data;

                return 1;
            });

        $recovery = $this->storage($connection)->issueToken($userId, self::TOKEN);

        static::assertInstanceOf(UserRecoveryStruct::class, $recovery);
        static::assertIsArray($row);
        static::assertSame(Uuid::fromHexToBytes($userId), $row['user_id']);
        static::assertSame(Hasher::hashSecretBinary(self::TOKEN), $row['token_verifier']);
        static::assertSame(self::NOW . '.000', $row['created_at']);
        static::assertIsString($row['id']);
        static::assertSame(Uuid::fromBytesToHex($row['id']), $recovery->getRecoveryId());
        static::assertSame($userId, $recovery->getUserId());
        static::assertSame('admin', $recovery->getUsername());
        static::assertSame('admin@example.com', $recovery->getUser()->getEmail());
        static::assertSame('Max', $recovery->getUser()->getFirstName());
        static::assertSame('Mustermann', $recovery->getUser()->getLastName());
    }

    public function testIssueTokenFillsLegacyHashColumnWithRandomSentinel(): void
    {
        $connection = $this->mockConnection(withLegacyHashColumn: true);
        $connection->method('fetchAssociative')->willReturn([
            'username' => 'admin',
            'email' => 'admin@example.com',
            'first_name' => 'Max',
            'last_name' => 'Mustermann',
        ]);

        $row = null;
        $connection
            ->expects($this->once())
            ->method('insert')
            ->willReturnCallback(function (string $table, array $data) use (&$row): int {
                $row = $data;

                return 1;
            });

        $this->storage($connection)->issueToken(Uuid::randomHex(), self::TOKEN);

        static::assertIsArray($row);
        // A guessable `hash = ''` would let a pre-upgrade node redeem the recovery without the emailed token.
        static::assertArrayHasKey('hash', $row);
        static::assertIsString($row['hash']);
        static::assertNotSame('', $row['hash']);
        static::assertSame(64, \strlen($row['hash']));
        static::assertNotSame(self::TOKEN, $row['hash']);
        static::assertNotSame(Hasher::hashSecretBinary(self::TOKEN), $row['hash']);
    }

    public function testIssueTokenOmitsLegacyHashColumnOnceDropped(): void
    {
        $connection = $this->mockConnection(withLegacyHashColumn: false);
        $connection->method('fetchAssociative')->willReturn([
            'username' => 'admin',
            'email' => 'admin@example.com',
            'first_name' => 'Max',
            'last_name' => 'Mustermann',
        ]);

        $row = null;
        $connection
            ->expects($this->once())
            ->method('insert')
            ->willReturnCallback(function (string $table, array $data) use (&$row): int {
                $row = $data;

                return 1;
            });

        $this->storage($connection)->issueToken(Uuid::randomHex(), self::TOKEN);

        static::assertIsArray($row);
        static::assertArrayNotHasKey('hash', $row);
    }

    public function testIssueTokenReturnsNullForUnknownOrInactiveUser(): void
    {
        $connection = $this->mockConnection();
        $connection->method('fetchAssociative')->willReturn(false);
        $connection->expects($this->never())->method('delete');
        $connection->expects($this->never())->method('insert');

        static::assertNull($this->storage($connection)->issueToken(Uuid::randomHex(), self::TOKEN));
    }

    public function testClaimRedeemsTokenAndPassesUserIdToCallback(): void
    {
        $userId = Uuid::randomHex();

        $connection = $this->mockConnection();
        $connection->method('fetchOne')->willReturn(Uuid::fromHexToBytes($userId));

        $params = null;
        $connection
            ->expects($this->once())
            ->method('executeStatement')
            ->willReturnCallback(function (string $sql, array $parameters) use (&$params): int {
                $params = $parameters;

                return 1;
            });

        $claimedUserId = null;
        $claimed = $this->storage($connection)->claim(self::TOKEN, function (string $id) use (&$claimedUserId): void {
            $claimedUserId = $id;
        });

        static::assertTrue($claimed);
        static::assertSame($userId, $claimedUserId);
        static::assertIsArray($params);
        static::assertSame(Hasher::hashSecretBinary(self::TOKEN), $params['verifier']);
    }

    public function testClaimReturnsFalseForUnknownToken(): void
    {
        $connection = $this->mockConnection();
        $connection->method('fetchOne')->willReturn(false);
        $connection->expects($this->never())->method('executeStatement');

        $claimed = $this->storage($connection)->claim(self::TOKEN, static function (): void {
            static::fail('claim must not update the password for an unknown token');
        });

        static::assertFalse($claimed);
    }

    public function testClaimReturnsFalseWhenConcurrentClaimWins(): void
    {
        $connection = $this->mockConnection();
        $connection->method('fetchOne')->willReturn(Uuid::randomBytes());
        $connection->expects($this->once())->method('executeStatement')->willReturn(0);

        $claimed = $this->storage($connection)->claim(self::TOKEN, static function (): void {
            static::fail('a losing claim must not update the password');
        });

        static::assertFalse($claimed);
    }

    public function testTokensExpireAfterThirtyMinutes(): void
    {
        static::assertSame('2026-11-27 09:30:00.000', $this->captureClaimThreshold());
    }

    public function testFindRecoveryMatchesOnTokenVerifier(): void
    {
        $recoveryId = Uuid::randomHex();
        $userId = Uuid::randomHex();

        $connection = $this->mockConnection();
        $connection
            ->expects($this->once())
            ->method('fetchAssociative')
            ->willReturnCallback(function (string $sql, array $params) use ($recoveryId, $userId): array {
                static::assertSame(Hasher::hashSecretBinary(self::TOKEN), $params['verifier']);
                static::assertArrayHasKey('threshold', $params);

                return [
                    'recovery_id' => $recoveryId,
                    'user_id' => $userId,
                    'created_at' => '2026-11-27 09:55:00.000',
                    'username' => 'admin',
                    'email' => 'admin@example.com',
                    'first_name' => null,
                    'last_name' => null,
                ];
            });

        $recovery = $this->storage($connection)->findRecovery(self::TOKEN);

        static::assertInstanceOf(UserRecoveryStruct::class, $recovery);
        static::assertSame($recoveryId, $recovery->getRecoveryId());
        static::assertSame($userId, $recovery->getUserId());
        static::assertSame('admin', $recovery->getUsername());
        static::assertSame('', $recovery->getUser()->getFirstName());
        static::assertSame('', $recovery->getUser()->getLastName());
    }

    public function testFindRecoveryByIdMatchesOnRecoveryId(): void
    {
        $recoveryId = Uuid::randomHex();

        $connection = $this->mockConnection();
        $connection
            ->expects($this->once())
            ->method('fetchAssociative')
            ->willReturnCallback(function (string $sql, array $params) use ($recoveryId): array {
                static::assertSame(Uuid::fromHexToBytes($recoveryId), $params['recoveryId']);

                return [
                    'recovery_id' => $recoveryId,
                    'user_id' => Uuid::randomHex(),
                    'created_at' => '2026-11-27 09:55:00.000',
                    'username' => 'admin',
                    'email' => 'admin@example.com',
                    'first_name' => 'Max',
                    'last_name' => 'Mustermann',
                ];
            });

        $recovery = $this->storage($connection)->findRecoveryById($recoveryId);

        static::assertInstanceOf(UserRecoveryStruct::class, $recovery);
        static::assertSame($recoveryId, $recovery->getRecoveryId());
    }

    public function testFindRecoveryReturnsNullWhenMissing(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturn(false);

        $storage = $this->storage($connection);

        static::assertNull($storage->findRecovery(self::TOKEN));
        static::assertNull($storage->findRecoveryById(Uuid::randomHex()));
    }

    private function captureClaimThreshold(): string
    {
        $connection = $this->mockConnection();

        $threshold = null;
        $connection
            ->expects($this->once())
            ->method('fetchOne')
            ->willReturnCallback(function (string $sql, array $params) use (&$threshold): bool {
                $threshold = $params['threshold'];

                return false;
            });

        $claimed = $this->storage($connection)->claim(self::TOKEN, static function (): void {
            static::fail('claim must not update the password for an expired token');
        });
        static::assertFalse($claimed);
        static::assertIsString($threshold);

        return $threshold;
    }

    private function mockConnection(bool $withLegacyHashColumn = false): Connection&MockObject
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->method('transactional')
            ->willReturnCallback(fn (callable $callback) => $callback($connection));

        $table = static::createStub(Table::class);
        $table
            ->method('hasColumn')
            ->willReturnCallback(static fn (string $column): bool => $withLegacyHashColumn && $column === 'hash');

        $schemaManager = static::createStub(AbstractSchemaManager::class);
        $schemaManager->method('introspectTableByUnquotedName')->willReturn($table);

        $connection->method('createSchemaManager')->willReturn($schemaManager);

        return $connection;
    }

    private function storage(Connection $connection): UserRecoveryStorage
    {
        return new UserRecoveryStorage($connection, new MockClock(self::NOW));
    }
}
