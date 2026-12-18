<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Adapter\SecretStore\LegacySecretImporter;
use Shopware\Core\Framework\Adapter\SecretStore\SecretStore;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityDeletedEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
final class TotpSecrets implements LegacySecretImporter
{
    private const ACTIVE = 'administration.totp';
    private const PENDING = 'administration.totp.pending';

    /**
     * @param \Closure(): SecretStore $store
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly \Closure $store,
        #[\SensitiveParameter]
        private readonly string $appSecret,
        #[\SensitiveParameter]
        private readonly ?string $previousAppSecret,
    ) {
    }

    public function put(string $id, #[\SensitiveParameter] string $secret, bool $pending): void
    {
        ($this->store)()->put($pending ? self::PENDING : self::ACTIVE, $id, $secret);
        $this->clearLegacy($id, $pending);
    }

    public function get(string $id, bool $pending, ?string $legacy): string
    {
        if ($legacy === null) {
            return ($this->store)()->get($pending ? self::PENDING : self::ACTIVE, $id) ?? throw ApiException::mfaChallenge('mfa_unavailable');
        }

        return $this->importCredential($id, $pending, $legacy) ?? throw ApiException::mfaChallenge('mfa_unavailable');
    }

    public function importLegacySecrets(): int
    {
        $total = 0;
        $after = '';
        do {
            [$after, $count] = $this->connection->transactional(function () use ($after): array {
                // Take the same factor lock as login and reset before reading either credential.
                $rows = $this->connection->fetchAllAssociative(
                    'SELECT user_id, legacy_secret, legacy_pending FROM user_totp
                     WHERE user_id > ? AND (legacy_secret IS NOT NULL OR legacy_pending IS NOT NULL)
                     ORDER BY user_id LIMIT 100 FOR UPDATE',
                    [$after]
                );
                $count = 0;
                foreach ($rows as $row) {
                    $after = $row['user_id'];
                    $id = Uuid::fromBytesToHex($after);
                    foreach (['legacy_secret' => false, 'legacy_pending' => true] as $column => $pending) {
                        if ($row[$column] === null) {
                            continue;
                        }
                        if ($this->importCredential($id, $pending, $row[$column]) === null) {
                            throw ApiException::legacyTotpImportFailed($id);
                        }
                        ++$count;
                    }
                }

                return [$after, $count];
            });
            $total += $count;
        } while ($count > 0);

        return $total;
    }

    public function delete(string $id, bool $pending): void
    {
        ($this->store)()->delete($pending ? self::PENDING : self::ACTIVE, $id);
        $this->clearLegacy($id, $pending);
    }

    public function onUserDeleted(EntityDeletedEvent $event): void
    {
        foreach ($event->getIds() as $id) {
            if (\is_string($id)) {
                $this->delete($id, true);
                $this->delete($id, false);
            }
        }
    }

    // Both login and rotation hold the factor lock until the write and legacy cleanup commit.
    private function importCredential(string $id, bool $pending, string $legacy): ?string
    {
        $size = \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if (\strlen($legacy) <= $size) {
            return null;
        }

        $purpose = $pending ? self::PENDING : self::ACTIVE;
        foreach ([$this->appSecret, $this->previousAppSecret] as $key) {
            if ($key === null || $key === '') {
                continue;
            }
            $seed = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                substr($legacy, $size),
                $purpose . ':' . $id,
                substr($legacy, 0, $size),
                Hasher::hashSecretBinary('admin-auth:' . $key)
            );
            if ($seed === false) {
                continue;
            }
            // Never replace an existing pairing with a conflicting legacy value.
            if (($this->store)()->get($purpose, $id) !== null) {
                return null;
            }
            $this->put($id, $seed, $pending);

            return $seed;
        }

        return null;
    }

    private function clearLegacy(string $id, bool $pending): void
    {
        $this->connection->update('user_totp', [($pending ? 'legacy_pending' : 'legacy_secret') => null], ['user_id' => Uuid::fromHexToBytes($id)]);
    }
}
