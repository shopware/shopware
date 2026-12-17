<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Api\Mfa\LocalMfa;
use Shopware\Core\Framework\Api\Mfa\MfaChallenge;
use Shopware\Core\Framework\Api\Mfa\TotpAuthenticator;
use Shopware\Core\Framework\Api\Mfa\TotpSecrets;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(LocalMfa::class)]
#[CoversClass(TotpAuthenticator::class)]
#[CoversClass(TotpSecrets::class)]
class LocalMfaTest extends TestCase
{
    public function testResetWithWeakKeyCannotChangeTheFactorOrRevokeSessions(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('transactional');
        $secrets = new TotpSecrets($connection, 'too-short');
        $mfa = new LocalMfa($connection, new MockClock(), new TotpAuthenticator(), $secrets, new NullLogger());
        $this->expectExceptionObject(new MfaChallenge('mfa_unavailable'));
        $mfa->reset(Uuid::randomHex(), null);
    }

    public function testResetTicketExpiresAtTheBoundaryAndSetupDoesNotUnlockTheAccount(): void
    {
        $now = 1768471200;
        $clock = new MockClock('@' . $now);
        $connection = static::createStub(Connection::class);
        $id = Uuid::randomHex();
        $appKey = random_bytes(32);
        $secrets = new TotpSecrets($connection, $appKey);
        $mfa = new LocalMfa($connection, $clock, new TotpAuthenticator(), $secrets, new NullLogger());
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
        $secrets = new TotpSecrets($connection, $appKey);
        $mfa = new LocalMfa($connection, $clock, new TotpAuthenticator(), $secrets, new NullLogger());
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
        $secrets = new TotpSecrets($connection, $appKey);
        $mfa = new LocalMfa($connection, $clock, new TotpAuthenticator(), $secrets, new NullLogger());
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

    public function testStateListingOnlyExposesEnrollmentStatus(): void
    {
        $connection = static::createStub(Connection::class);
        $enabled = Uuid::randomHex();
        $reset = Uuid::randomHex();
        $connection->method('fetchAllAssociative')->willReturn([
            ['user_id' => Uuid::fromHexToBytes($enabled), 'active' => 1],
            ['user_id' => Uuid::fromHexToBytes($reset), 'active' => 0],
        ]);
        $secrets = new TotpSecrets($connection, random_bytes(32));
        $mfa = new LocalMfa($connection, new MockClock(), new TotpAuthenticator(), $secrets, new NullLogger());
        static::assertSame([$enabled => 'enabled', $reset => 'reset'], $mfa->states());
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
