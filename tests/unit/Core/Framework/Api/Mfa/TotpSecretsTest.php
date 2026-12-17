<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\SecretStore\SecretCipher;
use Shopware\Core\Framework\Adapter\SecretStore\SecretStore;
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
    public function testImportsActiveSeedWithPreviousKeyAndClearsOnlyItsLegacyColumn(): void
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
        $connection->expects($this->once())->method('executeStatement')->willReturnCallback(static function (string $sql, array $parameters) use ($id, $cipher): int {
            static::assertSame(['administration.totp', $id, $cipher->currentId], \array_slice($parameters, 0, 3));
            static::assertSame('seed', $cipher->decrypt(...$parameters));

            return 1;
        });
        $connection->expects($this->once())->method('update')->with('user_totp', ['legacy_secret' => null], ['user_id' => Uuid::fromHexToBytes($id)]);
        $secrets = new TotpSecrets($connection, static fn (): SecretStore => $store, random_bytes(32), $oldKey);
        static::assertSame('seed', $secrets->get($id, false, $legacy));
    }

    public function testUnreadableLegacyRecordIsNeverDiscarded(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('update');
        $secrets = new TotpSecrets($connection, static fn (): never => throw new \LogicException(), random_bytes(32), null);
        $this->expectExceptionObject(new MfaChallenge('mfa_unavailable'));
        $secrets->get(Uuid::randomHex(), false, random_bytes(64));
    }
}
