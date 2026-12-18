<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\SecretStore\SecretCipher;
use Shopware\Core\Framework\Adapter\SecretStore\SecretStore;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Test\TestCaseHelper\TestUser;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Migration\V6_7\Migration1797590011ImportLegacyTotpSecrets;
use Shopware\Tests\Migration\MigrationTestTrait;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1797590011ImportLegacyTotpSecrets::class)]
class Migration1797590011ImportLegacyTotpSecretsTest extends TestCase
{
    use EnvTestBehaviour;
    use MigrationTestTrait;

    private Connection $connection;

    private Migration1797590011ImportLegacyTotpSecrets $migration;

    private string $owner;

    private string $appSecret;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();
        $this->migration = new Migration1797590011ImportLegacyTotpSecrets();
        $this->owner = TestUser::createNewTestUser($this->connection)->getUserId();
        $this->appSecret = Uuid::randomHex();
        $this->setEnvVars([
            'APP_SECRET' => $this->appSecret,
            'SHOPWARE_ENCRYPTION_KEY' => null,
            'SHOPWARE_PREVIOUS_ENCRYPTION_KEY' => null,
        ]);

        $this->connection->insert('user_totp', [
            'user_id' => Uuid::fromHexToBytes($this->owner),
            'active' => 1,
            'last_step' => 42,
            'setup_hash' => random_bytes(32),
            'setup_until' => 1800000000,
            'legacy_secret' => $this->encryptLegacySecret('administration.totp', 'active-seed'),
            'legacy_pending' => $this->encryptLegacySecret('administration.totp.pending', 'pending-seed'),
        ]);
    }

    public function testUpgradeImportsBothSecretsOnceAndPreservesEnrollmentState(): void
    {
        static::assertSame(1797590011, $this->migration->getCreationTimestamp());
        $sql = 'SELECT * FROM user_totp WHERE user_id = ?';
        $id = Uuid::fromHexToBytes($this->owner);
        $expected = $this->connection->fetchAssociative($sql, [$id]);
        static::assertIsArray($expected);
        $expected['legacy_secret'] = null;
        $expected['legacy_pending'] = null;

        $this->migration->update($this->connection);
        $this->migration->update($this->connection);

        static::assertSame($expected, $this->connection->fetchAssociative($sql, [$id]));
        $store = new SecretStore($this->connection, new SecretCipher($this->appSecret));
        static::assertSame('active-seed', $store->get('administration.totp', $this->owner));
        static::assertSame('pending-seed', $store->get('administration.totp.pending', $this->owner));
    }

    public function testFailedUpgradeCanResumeWithTheOriginalAppSecretAndWriteWithADedicatedKey(): void
    {
        $key = Uuid::randomHex();
        $this->setEnvVars(['APP_SECRET' => Uuid::randomHex(), 'SHOPWARE_ENCRYPTION_KEY' => $key]);
        try {
            $this->migration->update($this->connection);
            static::fail('An unavailable 6.6 key must stop the upgrade.');
        } catch (ApiException $exception) {
            static::assertSame(ApiException::LEGACY_TOTP_IMPORT_FAILED, $exception->getErrorCode());
        }

        $this->setEnvVars(['SHOPWARE_PREVIOUS_ENCRYPTION_KEY' => $this->appSecret]);
        $this->migration->update($this->connection);
        $this->setEnvVars(['SHOPWARE_PREVIOUS_ENCRYPTION_KEY' => null]);
        $this->migration->update($this->connection);

        $store = new SecretStore($this->connection, new SecretCipher($key));
        static::assertSame('active-seed', $store->get('administration.totp', $this->owner));
        static::assertSame('pending-seed', $store->get('administration.totp.pending', $this->owner));
    }

    public function testNoLegacySecretsRequiresNoEncryptionKey(): void
    {
        $this->connection->delete('user_totp', ['user_id' => Uuid::fromHexToBytes($this->owner)]);
        $this->setEnvVars(['APP_SECRET' => 'short']);

        $this->migration->update($this->connection);
        $this->migration->update($this->connection);

        static::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM secret_store WHERE owner_id = ?', [$this->owner]));
    }

    private function encryptLegacySecret(string $purpose, string $seed): string
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        return $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $seed,
            $purpose . ':' . $this->owner,
            $nonce,
            Hasher::hashSecretBinary('admin-auth:' . $this->appSecret)
        );
    }
}
