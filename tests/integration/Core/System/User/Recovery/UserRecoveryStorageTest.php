<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\System\User\Recovery;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\User\Recovery\UserRecoveryStorage;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * @internal
 */
#[Package('fundamentals@framework')]
class UserRecoveryStorageTest extends TestCase
{
    use ClockSensitiveTrait;
    use IntegrationTestBehaviour;

    private UserRecoveryStorage $storage;

    private Connection $connection;

    private string $userId;

    protected function setUp(): void
    {
        $this->storage = static::getContainer()->get(UserRecoveryStorage::class);
        $this->connection = static::getContainer()->get(Connection::class);
        $this->userId = $this->createUser();
    }

    public function testStorageHoldsOnlyTheDigestAndNeverTheToken(): void
    {
        $token = 'a-recovery-token';

        $recovery = $this->storage->issueToken($this->userId, $token);
        static::assertNotNull($recovery);

        $row = $this->connection->fetchAssociative(
            'SELECT * FROM user_recovery WHERE id = :id',
            ['id' => Uuid::fromHexToBytes($recovery->getRecoveryId())]
        );
        static::assertIsArray($row);

        static::assertSame(hash('sha256', $token, true), $row['token_verifier']);
        static::assertSame(32, \strlen($row['token_verifier']));

        // No column anywhere in the row may contain the token.
        foreach ($row as $column => $value) {
            static::assertNotSame($token, $value, \sprintf('Column "%s" leaked the recovery token.', $column));
        }

        // The legacy column is filled with a random sentinel, never the empty-string default. A pre-upgrade
        // node redeeming a guessable `hash = ''` during a rolling deployment would otherwise take over the
        // account without the emailed token.
        static::assertIsString($row['hash']);
        static::assertNotSame('', $row['hash']);
        static::assertSame(64, \strlen($row['hash']));
        static::assertNotSame($token, $row['hash']);
    }

    public function testTheStoredDigestIsNotItselfACredential(): void
    {
        $token = 'a-recovery-token';
        static::assertNotNull($this->storage->issueToken($this->userId, $token));

        static::assertNull($this->storage->findRecovery(hash('sha256', $token)));
        static::assertNull($this->storage->findRecovery(hash('sha256', $token, true)));
        static::assertNotNull($this->storage->findRecovery($token));
    }

    public function testCheckingAndClaimingRequireTheExactToken(): void
    {
        static::assertNotNull($this->storage->issueToken($this->userId, 'RecoveryToken'));

        static::assertNull($this->storage->findRecovery('recoveryToken'));
        static::assertFalse($this->storage->claim('recoveryToken', static fn (): never => static::fail('An inexact token was accepted.')));
        static::assertTrue($this->storage->claim('RecoveryToken', static function (): void {}));
    }

    public function testRotationReplacesTheOutstandingLinkAndItsRowId(): void
    {
        $first = $this->storage->issueToken($this->userId, 'first');
        $second = $this->storage->issueToken($this->userId, 'second');

        static::assertNotNull($first);
        static::assertNotNull($second);
        static::assertNotSame($first->getRecoveryId(), $second->getRecoveryId());

        static::assertNull($this->storage->findRecovery('first'));
        static::assertNotNull($this->storage->findRecovery('second'));

        static::assertSame(
            1,
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM user_recovery WHERE user_id = :id',
                ['id' => Uuid::fromHexToBytes($this->userId)]
            )
        );
    }

    public function testRecipientDetailsComeFromTheAccount(): void
    {
        $recovery = $this->storage->issueToken($this->userId, 'token');
        static::assertNotNull($recovery);

        static::assertSame($this->userId, $recovery->getUserId());
        static::assertSame('recovery-' . $this->userId, $recovery->getUsername());
        static::assertSame($this->userId . '@example.test', $recovery->getUser()->getEmail());
        static::assertSame('Recovery', $recovery->getUser()->getFirstName());
        static::assertSame('Test', $recovery->getUser()->getLastName());
    }

    public function testAnInactiveAccountCanNeitherBeIssuedNorResolved(): void
    {
        static::assertNotNull($this->storage->issueToken($this->userId, 'token'));

        $this->connection->update('user', ['active' => 0], ['id' => Uuid::fromHexToBytes($this->userId)]);

        // The outstanding link stops resolving and stops being redeemable.
        static::assertNull($this->storage->findRecovery('token'));
        static::assertFalse($this->storage->claim('token', static fn (): never => static::fail('An inactive account was recovered.')));
        static::assertNull($this->storage->issueToken($this->userId, 'another'));
    }

    public function testFindByIdResolvesADeliverableRecoveryOnly(): void
    {
        $recovery = $this->storage->issueToken($this->userId, 'token');
        static::assertNotNull($recovery);

        static::assertSame(
            $recovery->getRecoveryId(),
            $this->storage->findRecoveryById($recovery->getRecoveryId())?->getRecoveryId()
        );

        // A superseded id is not deliverable.
        static::assertNotNull($this->storage->issueToken($this->userId, 'newer'));
        static::assertNull($this->storage->findRecoveryById($recovery->getRecoveryId()));

        // Neither is a consumed one.
        $newer = $this->storage->findRecovery('newer');
        static::assertNotNull($newer);
        static::assertTrue($this->storage->claim('newer', static function (): void {}));
        static::assertNull($this->storage->findRecoveryById($newer->getRecoveryId()));
    }

    public function testExactlyOneClaimWins(): void
    {
        static::assertNotNull($this->storage->issueToken($this->userId, 'token'));

        $applied = 0;
        $increment = static function () use (&$applied): void {
            ++$applied;
        };

        static::assertTrue($this->storage->claim('token', $increment));
        static::assertFalse($this->storage->claim('token', $increment));
        static::assertSame(1, $applied, 'The password update ran more than once.');

        static::assertNull($this->storage->findRecovery('token'));
    }

    public function testAFailedPasswordUpdateRollsBackAndLeavesTheLinkRedeemable(): void
    {
        static::assertNotNull($this->storage->issueToken($this->userId, 'token'));

        try {
            $this->storage->claim('token', static function (): void {
                throw new \RuntimeException('password policy violated');
            });
            static::fail('The failure inside the password update was swallowed.');
        } catch (\RuntimeException $e) {
            static::assertSame('password policy violated', $e->getMessage());
        }

        static::assertNotNull($this->storage->findRecovery('token'), 'A rejected reset consumed the link.');
        static::assertTrue($this->storage->claim('token', static function (): void {}));
    }

    public function testRedemptionExpiresExactlyAtTheValidityBoundary(): void
    {
        $lifetime = 1800;
        $clock = static::mockTime('2026-09-17T12:00:00.000Z');

        static::assertNotNull($this->storage->issueToken($this->userId, 'token'));

        $clock->sleep($lifetime - 0.001);
        static::assertNotNull($this->storage->findRecovery('token'), 'The link expired early.');

        $clock->sleep(0.001);
        static::assertNull($this->storage->findRecovery('token'), 'The link outlived its validity window.');
        static::assertFalse($this->storage->claim('token', static fn (): never => static::fail('An expired link was redeemed.')));
    }

    private function createUser(): string
    {
        $userId = Uuid::randomHex();

        $this->connection->insert('user', [
            'id' => Uuid::fromHexToBytes($userId),
            'locale_id' => $this->connection->fetchOne(
                'SELECT locale_id FROM language WHERE id = :id',
                ['id' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)]
            ),
            'first_name' => 'Recovery',
            'last_name' => 'Test',
            'username' => 'recovery-' . $userId,
            'email' => $userId . '@example.test',
            'password' => TestDefaults::HASHED_PASSWORD,
            'active' => 1,
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        return $userId;
    }
}
