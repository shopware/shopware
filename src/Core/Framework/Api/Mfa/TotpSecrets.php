<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Mfa;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
final class TotpSecrets
{
    public function __construct(
        private readonly Connection $connection,
        #[\SensitiveParameter]
        private readonly string $appSecret,
    ) {
    }

    public function ensureAvailable(): void
    {
        if (\strlen($this->appSecret) < 32
            || !\function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')
            || !\function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_decrypt')) {
            throw ApiException::mfaChallenge('mfa_unavailable');
        }
    }

    public function put(string $id, #[\SensitiveParameter] string $secret, bool $pending): void
    {
        $key = $this->key();
        $nonce = random_bytes(\SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $encrypted = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($secret, $this->context($id, $pending), $nonce, $key);
        $this->write($id, $pending, $nonce . $encrypted);
    }

    public function get(string $id, bool $pending, ?string $encrypted): string
    {
        $key = $this->key();
        $size = \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($encrypted !== null && \strlen($encrypted) > $size) {
            $secret = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                substr($encrypted, $size),
                $this->context($id, $pending),
                substr($encrypted, 0, $size),
                $key
            );
            if ($secret !== false) {
                return $secret;
            }
        }

        throw ApiException::mfaChallenge('mfa_unavailable');
    }

    public function delete(string $id, bool $pending): void
    {
        $this->write($id, $pending, null);
    }

    private function write(string $id, bool $pending, ?string $value): void
    {
        $this->connection->update('user_totp', [($pending ? 'legacy_pending' : 'legacy_secret') => $value], ['user_id' => Uuid::fromHexToBytes($id)]);
    }

    private function context(string $id, bool $pending): string
    {
        return ($pending ? 'administration.totp.pending' : 'administration.totp') . ':' . $id;
    }

    private function key(): string
    {
        $this->ensureAvailable();

        return Hasher::hashSecretBinary('admin-auth:' . $this->appSecret);
    }
}
