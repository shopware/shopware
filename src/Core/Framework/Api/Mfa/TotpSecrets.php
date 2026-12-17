<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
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
final class TotpSecrets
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

        // Import 6.6 credentials inside the caller's row lock. Authentication failure must keep the original.
        $size = \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if (\strlen($legacy) > $size) {
            foreach ([$this->appSecret, $this->previousAppSecret] as $key) {
                if ($key === null || $key === '') {
                    continue;
                }
                $seed = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                    substr($legacy, $size),
                    ($pending ? self::PENDING : self::ACTIVE) . ':' . $id,
                    substr($legacy, 0, $size),
                    Hasher::hashSecretBinary('admin-auth:' . $key)
                );
                if ($seed !== false) {
                    $this->put($id, $seed, $pending);

                    return $seed;
                }
            }
        }

        throw ApiException::mfaChallenge('mfa_unavailable');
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

    private function clearLegacy(string $id, bool $pending): void
    {
        $this->connection->update('user_totp', [($pending ? 'legacy_pending' : 'legacy_secret') => null], ['user_id' => Uuid::fromHexToBytes($id)]);
    }
}
