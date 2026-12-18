<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
use League\OAuth2\Server\Exception\OAuthServerException;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Adapter\SecretStore\SecretCipher;
use Shopware\Core\Framework\Adapter\SecretStore\SecretStore;
use Shopware\Core\Framework\Api\Mfa\LocalMfa;
use Shopware\Core\Framework\Api\Mfa\MfaChallenge;
use Shopware\Core\Framework\Api\Mfa\MfaPolicy;
use Shopware\Core\Framework\Api\Mfa\TotpAuthenticator;
use Shopware\Core\Framework\Api\Mfa\TotpSecrets;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\RateLimiter;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(LocalMfa::class)]
class LocalMfaTest extends TestCase
{
    public function testResetTicketExpiresAtTheBoundaryAndSetupDoesNotUnlockTheAccount(): void
    {
        $now = 1768471200;
        $clock = new MockClock('@' . $now);
        $connection = static::createStub(Connection::class);
        $id = Uuid::randomHex();
        $mfa = $this->createMfa($connection, $clock);
        $ticket = bin2hex(random_bytes(24));
        $state = [
            'username' => 'alice',
            'active' => 0,
            'reset_hash' => Hasher::hashSecretBinary($ticket),
            'reset_until' => $clock->now()->getTimestamp() + 900,
        ];
        $connection->method('fetchAssociative')->willReturn($state);
        $clock->sleep(899);
        $setup = $this->challenge($mfa, $id, ['mfa_ticket' => $ticket], 'mfa_setup');
        static::assertNotSame($ticket, $setup['ticket']);
        $clock->sleep(1);
        $this->challenge($mfa, $id, ['mfa_ticket' => $ticket], 'mfa_reset_required');
    }

    public function testOnlyANewCodeCanUnlockTheEnrolledAccount(): void
    {
        $now = 1768471200;
        $clock = new MockClock('@' . $now);
        $connection = static::createStub(Connection::class);
        $id = Uuid::randomHex();
        $otp = TOTP::createFromSecret('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ');
        $store = $this->createStoreWithSecret('administration.totp', $id, $otp->getSecret());
        $mfa = $this->createMfa($connection, $clock, $store);
        $state = [
            'username' => 'alice',
            'active' => 1,
            'reset_hash' => null,
            'last_step' => intdiv($now, 30) - 1,
        ];
        $connection->method('fetchAssociative')->willReturn($state);
        $this->challenge($mfa, $id, [], 'mfa_required');
        $this->challenge($mfa, $id, ['totp' => $otp->at($now - 30)], 'mfa_invalid');
        $mfa->authenticate($id, ['totp' => $otp->at($now)]);
    }

    public function testSetupTicketIsBoundToItsPendingSeedAndExpiresAfterTenMinutes(): void
    {
        $now = 1768471200;
        $clock = new MockClock('@' . $now);
        $connection = static::createStub(Connection::class);
        $id = Uuid::randomHex();
        $otp = TOTP::generate();
        $store = $this->createStoreWithSecret('administration.totp.pending', $id, $otp->getSecret());
        $mfa = $this->createMfa($connection, $clock, $store);
        $ticket = bin2hex(random_bytes(24));
        $state = [
            'active' => 0,
            'reset_hash' => null,
            'setup_hash' => Hasher::hashSecretBinary($ticket),
            'setup_until' => $now + 600,
        ];
        $connection->method('fetchAssociative')->willReturn($state);
        $revoked = [];
        $connection->method('delete')->willReturnCallback(static function (string $table, array $criteria) use (&$revoked): int {
            $revoked[$table] = $criteria;

            return 1;
        });
        $confirm = ['mfa_action' => 'confirm', 'mfa_ticket' => $ticket, 'totp' => $otp->at($now + 599)];
        $this->challenge($mfa, $id, ['mfa_ticket' => 'wrong'] + $confirm, 'mfa_expired');
        $this->challenge($mfa, $id, ['totp' => ''] + $confirm, 'mfa_invalid');
        $clock->sleep(599);
        $mfa->authenticate($id, $confirm);
        static::assertSame(['user_id' => Uuid::fromHexToBytes($id)], $revoked['refresh_token']);
        $clock->sleep(1);
        $this->challenge($mfa, $id, $confirm, 'mfa_expired');
    }

    public function testResetStoresOnlyTheDigestAndClearsUnfinishedSetup(): void
    {
        $clock = new MockClock();
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturn(['username' => 'alice']);
        $connection->method('transactional')->willReturnCallback(static fn (\Closure $callback): string => $callback());
        $state = [];
        $connection->method('update')->willReturnCallback(static function (string $table, array $values) use (&$state): int {
            if ($table === 'user_mfa') {
                $state = array_replace($state, $values);
            }

            return 1;
        });
        $ticket = $this->createMfa($connection, $clock)->reset(Uuid::randomHex(), null);
        static::assertSame(Hasher::hashSecretBinary($ticket), $state['reset_hash']);
        static::assertSame($clock->now()->getTimestamp() + 900, $state['reset_until']);
        static::assertNull($state['setup_hash']);
        static::assertSame(0, $state['active']);
    }

    public function testPasswordAloneCannotStartEnrollmentOnceRequired(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(1);
        $connection->method('fetchAssociative')->willReturn(['active' => null, 'reset_hash' => null]);
        $mfa = $this->createMfa($connection, new MockClock());
        $id = Uuid::randomHex();
        $this->challenge($mfa, $id, [], 'mfa_enrollment_required');
        $this->challenge($mfa, $id, ['mfa_action' => 'setup'], 'mfa_enrollment_required');
    }

    #[TestWith(['password'])]
    #[TestWith([null])]
    public function testNewRequirementBlocksRefreshWithoutAVerifiedLogin(?string $method): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(1);
        $mfa = $this->createMfa($connection, new MockClock());
        $this->expectException(OAuthServerException::class);
        $mfa->ensureRefreshAllowed(Uuid::randomHex(), $method);
    }

    #[TestWith(['sso'])]
    #[TestWith(['totp'])]
    public function testVerifiedSessionsCanRefreshWithoutAnotherChallenge(string $method): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchOne');
        $mfa = $this->createMfa($connection, new MockClock());
        $mfa->ensureRefreshAllowed(Uuid::randomHex(), $method);
    }

    public function testStateListingOnlyExposesEnrollmentStatus(): void
    {
        $connection = static::createStub(Connection::class);
        $enabled = Uuid::randomHex();
        $reset = Uuid::randomHex();
        $connection->method('fetchAllAssociative')->willReturn([
            ['user_id' => Uuid::fromHexToBytes($enabled), 'active' => 1],
            ['user_id' => Uuid::fromHexToBytes($reset), 'active' => 0],
        ]);
        $mfa = $this->createMfa($connection, new MockClock());
        static::assertSame([$enabled => 'enabled', $reset => 'reset'], $mfa->states());
    }

    private function createStoreWithSecret(string $purpose, string $owner, string $secret): SecretStore
    {
        $cipher = new SecretCipher(random_bytes(32));
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturn([
            'key_id' => $cipher->currentId,
            'ciphertext' => $cipher->encrypt($purpose, $owner, $secret),
        ]);

        return new SecretStore($connection, $cipher);
    }

    private function createMfa(Connection $connection, MockClock $clock, ?SecretStore $store = null): LocalMfa
    {
        $store ??= new SecretStore(static::createStub(Connection::class), new SecretCipher(random_bytes(32)));
        $secrets = new TotpSecrets(static fn (): SecretStore => $store);

        $logger = new NullLogger();
        $policy = new MfaPolicy($connection, $logger);

        return new LocalMfa($connection, $clock, new TotpAuthenticator(), $secrets, static::createStub(RateLimiter::class), $logger, $policy);
    }

    /**
     * @param array<string, string> $fields
     *
     * @return array<string, string>
     */
    private function challenge(LocalMfa $mfa, string $id, array $fields, string $expected): array
    {
        try {
            $mfa->authenticate($id, $fields);
            static::fail('Expected challenge ' . $expected);
        } catch (MfaChallenge $challenge) {
            static::assertSame($expected, $challenge->getMessage());

            return json_decode((string) $challenge->response()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        }
    }
}
