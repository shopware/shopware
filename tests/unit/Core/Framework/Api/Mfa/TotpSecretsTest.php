<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\SecretStore\SecretCipher;
use Shopware\Core\Framework\Adapter\SecretStore\SecretStore;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Mfa\MfaChallenge;
use Shopware\Core\Framework\Api\Mfa\TotpSecrets;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TotpSecrets::class)]
class TotpSecretsTest extends TestCase
{
    public function testBulkImportUsesPreviousKeyAndClearsOnlyTheActiveLegacyColumn(): void
    {
        $connection = $this->createMock(Connection::class);
        $id = Uuid::randomHex();
        $oldKey = random_bytes(32);
        $nonce = random_bytes(\SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $legacy = $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            'seed',
            'administration.totp:' . $id,
            $nonce,
            Hasher::hashSecretBinary('admin-auth:' . $oldKey)
        );
        $cipher = new SecretCipher(random_bytes(32));
        $store = new SecretStore($connection, $cipher);
        $connection->method('transactional')->willReturnCallback(static fn (\Closure $batch): array => $batch());
        $connection->method('fetchAllAssociative')->willReturn([[
            'user_id' => Uuid::fromHexToBytes($id),
            'legacy_secret' => $legacy,
            'legacy_pending' => null,
        ]], []);
        $connection->method('fetchAssociative')->willReturn(false);
        $connection->expects($this->once())->method('executeStatement')->willReturnCallback(static function (string $sql, array $parameters) use ($id, $cipher): int {
            static::assertSame(['administration.totp', $id, $cipher->currentId], \array_slice($parameters, 0, 3));
            static::assertSame('seed', $cipher->decrypt(...$parameters));

            return 1;
        });
        $connection->expects($this->once())->method('update')->with('user_totp', ['legacy_secret' => null], ['user_id' => Uuid::fromHexToBytes($id)]);
        $secrets = new TotpSecrets($connection, static fn (): SecretStore => $store, random_bytes(32), $oldKey);
        static::assertSame(1, $secrets->importLegacySecrets());
    }

    public function testBulkImportDoesNotOverwriteAnExistingPendingCredential(): void
    {
        $connection = $this->createMock(Connection::class);
        $id = Uuid::randomHex();
        $appKey = random_bytes(32);
        $nonce = random_bytes(\SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $legacy = $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            'previous-pairing',
            'administration.totp.pending:' . $id,
            $nonce,
            Hasher::hashSecretBinary('admin-auth:' . $appKey)
        );
        $cipher = new SecretCipher(random_bytes(32));
        $store = new SecretStore($connection, $cipher);
        $connection->method('transactional')->willReturnCallback(static fn (\Closure $batch): array => $batch());
        $connection->method('fetchAllAssociative')->willReturn([[
            'user_id' => Uuid::fromHexToBytes($id),
            'legacy_secret' => null,
            'legacy_pending' => $legacy,
        ]], []);
        $connection->method('fetchAssociative')->willReturn([
            'key_id' => $cipher->currentId,
            'ciphertext' => $cipher->encrypt('administration.totp.pending', $id, 'new-pairing'),
        ]);
        $connection->expects($this->never())->method('executeStatement');
        $connection->expects($this->never())->method('update');
        $secrets = new TotpSecrets($connection, static fn (): SecretStore => $store, $appKey, null);
        $this->expectExceptionObject(ApiException::legacyTotpImportFailed($id));
        $secrets->importLegacySecrets();
    }

    public function testUnreadableLegacyRecordIsNeverDiscarded(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAssociative')->willReturn(false);
        $connection->expects($this->never())->method('executeStatement');
        $connection->expects($this->never())->method('update');
        $store = new SecretStore($connection, new SecretCipher(random_bytes(32)));
        $secrets = new TotpSecrets($connection, static fn (): SecretStore => $store, random_bytes(32), null);
        $this->expectExceptionObject(new MfaChallenge('mfa_unavailable'));
        $secrets->get(Uuid::randomHex(), false, random_bytes(64));
    }
}
