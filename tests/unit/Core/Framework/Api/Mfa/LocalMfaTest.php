<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
use League\OAuth2\Server\Exception\OAuthServerException;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Adapter\SecretStore\SecretCipher;
use Shopware\Core\Framework\Adapter\SecretStore\SecretStore;
use Shopware\Core\Framework\Api\Mfa\LocalMfa;
use Shopware\Core\Framework\Api\Mfa\MfaChallenge;
use Shopware\Core\Framework\Api\Mfa\MfaPolicy;
use Shopware\Core\Framework\Api\Mfa\MfaProof;
use Shopware\Core\Framework\Api\Mfa\TotpAuthenticator;
use Shopware\Core\Framework\Api\Mfa\TotpSecrets;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(LocalMfa::class)]
#[CoversClass(TotpAuthenticator::class)]
#[CoversClass(TotpSecrets::class)]
class LocalMfaTest extends TestCase
{
    public function testResetTicketExpiresAtTheBoundaryAndSetupDoesNotUnlockTheAccount(): void
    {
        $now = 1768471200;
        $clock = new MockClock('@' . $now);
        $connection = static::createStub(Connection::class);
        $id = Uuid::randomHex();
        $appKey = random_bytes(32);
        $mfa = $this->createMfa($connection, $clock, $appKey);
        $ticket = bin2hex(random_bytes(24));
        $state = [
            'username' => 'alice',
            'active' => 0,
            'retry_at' => 0,
            'reset_hash' => Hasher::hashSecretBinary($ticket),
            'reset_until' => $clock->now()->getTimestamp() + 900,
        ];
        $connection->method('fetchAssociative')->willReturn($state);
        $clock->sleep(899);
        $setup = $this->challenge($mfa, $id, ['mfa_ticket' => $ticket], 'mfa_setup');
        static::assertNotSame($ticket, $setup['ticket']);
        static::assertStringStartsWith('data:image/svg+xml;base64,', $setup['qr']);
        $clock->sleep(1);
        $this->challenge($mfa, $id, ['mfa_ticket' => $ticket], 'mfa_reset_required');
    }

    public function testOnlyANewCodeCanUnlockTheEnrolledAccount(): void
    {
        $now = 1768471200;
        $clock = new MockClock('@' . $now);
        $connection = static::createStub(Connection::class);
        $id = Uuid::randomHex();
        $appKey = random_bytes(32);
        $mfa = $this->createMfa($connection, $clock, $appKey);
        $otp = TOTP::createFromSecret('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ');
        $nonce = random_bytes(\SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $encrypted = $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $otp->getSecret(),
            'administration.totp:' . $id,
            $nonce,
            Hasher::hashSecretBinary('admin-auth:' . $appKey)
        );
        $state = [
            'username' => 'alice',
            'active' => 1,
            'reset_hash' => null,
            'attempts' => 4,
            'retry_at' => 0,
            'last_step' => intdiv($now, 30) - 1,
            'legacy_secret' => $encrypted,
        ];
        $connection->method('fetchAssociative')->willReturn($state, $state, array_replace($state, ['retry_at' => $now + 300]), $state);
        $this->challenge($mfa, $id, [], 'mfa_required');
        $this->challenge($mfa, $id, ['totp' => $otp->at($now - 30)], 'mfa_invalid');
        $this->challenge($mfa, $id, ['totp' => $otp->at($now)], 'mfa_throttled');
        $clock->sleep(300);
        $mfa->authenticate($id, ['totp' => $otp->at($now + 300)]);
    }

    public function testSetupTicketIsBoundToItsPendingSeedAndExpiresAfterTenMinutes(): void
    {
        $now = 1768471200;
        $clock = new MockClock('@' . $now);
        $connection = static::createStub(Connection::class);
        $id = Uuid::randomHex();
        $appKey = random_bytes(32);
        $mfa = $this->createMfa($connection, $clock, $appKey);
        $otp = TOTP::generate();
        $nonce = random_bytes(\SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $ticket = bin2hex(random_bytes(24));
        $state = [
            'active' => 0,
            'reset_hash' => null,
            'attempts' => 0,
            'retry_at' => 0,
            'setup_hash' => Hasher::hashSecretBinary($ticket),
            'setup_until' => $now + 600,
            'legacy_pending' => $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
                $otp->getSecret(),
                'administration.totp.pending:' . $id,
                $nonce,
                Hasher::hashSecretBinary('admin-auth:' . $appKey)
            ),
        ];
        $connection->method('fetchAssociative')->willReturn($state);
        $revoked = [];
        $connection->method('delete')->willReturnCallback(static function (string $table, array $criteria) use (&$revoked): int {
            $revoked[$table] = $criteria;

            return 1;
        });
        $confirm = ['mfa_action' => 'confirm', 'mfa_ticket' => $ticket, 'totp' => $otp->at($now + 599)];
        $this->challenge($mfa, $id, ['mfa_ticket' => 'wrong'] + $confirm, 'mfa_expired');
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
            if ($table === 'user_totp') {
                $state = array_replace($state, $values);
            }

            return 1;
        });
        $ticket = $this->createMfa($connection, $clock, random_bytes(32))->reset(Uuid::randomHex(), null);
        static::assertSame(Hasher::hashSecretBinary($ticket), $state['reset_hash']);
        static::assertSame($clock->now()->getTimestamp() + 900, $state['reset_until']);
        static::assertNull($state['setup_hash']);
        static::assertSame(0, $state['active']);
    }

    public function testPasswordAloneCannotStartEnrollmentOnceRequired(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(0);
        $connection->method('fetchAssociative')->willReturn(['active' => null, 'reset_hash' => null]);
        $mfa = $this->createMfa($connection, new MockClock(), random_bytes(32));
        $id = Uuid::randomHex();
        $this->challenge($mfa, $id, [], 'mfa_enrollment_required');
        $this->challenge($mfa, $id, ['mfa_action' => 'setup'], 'mfa_enrollment_required');
    }

    public function testRefreshKeepsTheOriginalLoginMethodAndVerificationTime(): void
    {
        $clock = new MockClock();
        $now = $clock->now()->getTimestamp();
        $id = Uuid::randomHex();
        $connection = static::createStub(Connection::class);
        $stored = [];
        $connection->method('insert')->willReturnCallback(static function (string $table, array $row) use (&$stored): int {
            $stored[] = $row['token_hash'];

            return 1;
        });
        $mfa = $this->createMfa($connection, $clock, random_bytes(32));
        $mfa->bindRefresh($id, 'local', $now, $now + 7200);
        $mfa->bindSso($id, 'external', $now + 7200);
        static::assertSame([Hasher::hashSecretBinary('refresh:local'), Hasher::hashSecretBinary('sso:external')], $stored);
        $connection->method('fetchOne')->willReturn($stored[0], $stored[1], false, 60, 60);
        static::assertSame('password', $mfa->origin($id, 'local'));
        static::assertSame('sso', $mfa->origin($id, 'external'));
        static::assertNull($mfa->origin($id, 'legacy'));
        $connection->method('fetchAssociative')->willReturn(['verified_at' => $now, 'last_updated_password_at' => null]);
        $clock->sleep(3599);
        static::assertSame($now, $mfa->refresh($id, 'local'));
        $clock->sleep(1);
        $this->expectException(OAuthServerException::class);
        $mfa->refresh($id, 'local');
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
        $mfa = $this->createMfa($connection, new MockClock(), random_bytes(32));
        static::assertSame([$enabled => 'enabled', $reset => 'reset'], $mfa->states());
    }

    private function createMfa(Connection $connection, MockClock $clock, string $appKey): LocalMfa
    {
        $store = new SecretStore($connection, new SecretCipher(random_bytes(32)));
        $secrets = new TotpSecrets($connection, static fn (): SecretStore => $store, random_bytes(32), $appKey);

        $logger = new NullLogger();
        $policy = new MfaPolicy($connection, $logger);
        $proof = new MfaProof($connection, new RequestStack(), $clock);

        return new LocalMfa($connection, $clock, new TotpAuthenticator(), $secrets, $logger, $policy, $proof);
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
