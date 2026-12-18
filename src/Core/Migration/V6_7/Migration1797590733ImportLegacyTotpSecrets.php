<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\DevOps\Environment\EnvironmentHelper;
use Shopware\Core\Framework\Adapter\SecretStore\SecretCipher;
use Shopware\Core\Framework\Adapter\SecretStore\SecretStore;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationException;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Util\Database\TableHelper;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
class Migration1797590733ImportLegacyTotpSecrets extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1797590733;
    }

    public function update(Connection $connection): void
    {
        if (!TableHelper::columnExists($connection, 'user_mfa', 'totp_secrets')
            || !$connection->fetchOne('SELECT 1 FROM user_mfa WHERE totp_secrets IS NOT NULL LIMIT 1')) {
            return;
        }

        $appSecret = (string) EnvironmentHelper::getVariable('APP_SECRET');
        $key = (string) EnvironmentHelper::getVariable('SHOPWARE_ENCRYPTION_KEY', $appSecret);
        $store = new SecretStore($connection, new SecretCipher($key));
        $keys = [];
        foreach ([$appSecret, (string) EnvironmentHelper::getVariable('SHOPWARE_PREVIOUS_ENCRYPTION_KEY')] as $secret) {
            if ($secret !== '') {
                $keys[] = Hasher::hashSecretBinary('admin-auth:' . $secret);
            }
        }

        $after = '';
        do {
            $after = $connection->transactional(function () use ($connection, $store, $keys, $after): ?string {
                $rows = $connection->fetchAllAssociative(
                    'SELECT user_id, active, setup_hash, totp_secrets FROM user_mfa
                     WHERE user_id > ? AND totp_secrets IS NOT NULL ORDER BY user_id LIMIT 100 FOR UPDATE',
                    [$after]
                );
                if ($rows === []) {
                    return null;
                }

                foreach ($rows as $row) {
                    $id = Uuid::fromBytesToHex($row['user_id']);
                    $seeds = $this->decrypt($row['totp_secrets'], $id, $keys);
                    if (isset($seeds['active']) !== (bool) $row['active'] || isset($seeds['pending']) !== ($row['setup_hash'] !== null)) {
                        throw MigrationException::migrationError(\sprintf('The 6.6 TOTP secrets do not match the enrollment state for user %s.', $id));
                    }
                    foreach ($seeds as $type => $seed) {
                        $purpose = $type === 'active' ? 'administration.totp' : 'administration.totp.pending';
                        if ($store->get($purpose, $id) !== null) {
                            throw MigrationException::migrationError(\sprintf('A %s secret already exists for user %s.', $purpose, $id));
                        }
                        $store->put($purpose, $id, $seed);
                    }
                    $connection->update('user_mfa', ['totp_secrets' => null], ['user_id' => $row['user_id']]);
                }

                return $rows[array_key_last($rows)]['user_id'];
            });
        } while ($after !== null);
    }

    /**
     * @param list<string> $keys
     *
     * @return array<'active'|'pending', non-empty-string>
     */
    private function decrypt(string $legacy, string $id, #[\SensitiveParameter] array $keys): array
    {
        $size = \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if (\strlen($legacy) > $size) {
            foreach ($keys as $key) {
                $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                    substr($legacy, $size),
                    'administration.totp:' . $id,
                    substr($legacy, 0, $size),
                    $key
                );
                if ($plaintext === false) {
                    continue;
                }
                $seeds = json_decode($plaintext, true);
                if (!\is_array($seeds) || $seeds === []) {
                    break;
                }
                $validated = [];
                foreach ($seeds as $type => $seed) {
                    if (!\in_array($type, ['active', 'pending'], true) || !\is_string($seed) || $seed === '') {
                        throw MigrationException::migrationError(\sprintf('Invalid 6.6 TOTP secret for user %s.', $id));
                    }
                    $validated[$type] = $seed;
                }

                return $validated;
            }
        }

        throw MigrationException::migrationError(\sprintf('Cannot decrypt the 6.6 TOTP secret for user %s. Check the original APP_SECRET.', $id));
    }
}
