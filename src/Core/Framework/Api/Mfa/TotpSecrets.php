<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Mfa;

use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;

/**
 * @internal
 */
#[Package('framework')]
final class TotpSecrets
{
    public function __construct(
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

    public function encrypt(string $id, #[\SensitiveParameter] ?string $active, #[\SensitiveParameter] ?string $pending): string
    {
        $key = $this->key();
        $nonce = random_bytes(\SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $seeds = array_filter(['active' => $active, 'pending' => $pending], static fn (?string $seed): bool => $seed !== null);

        return $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            json_encode($seeds, \JSON_THROW_ON_ERROR),
            'administration.totp:' . $id,
            $nonce,
            $key
        );
    }

    public function decrypt(string $id, ?string $encrypted, bool $pending): string
    {
        $key = $this->key();
        $size = \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($encrypted !== null && \strlen($encrypted) > $size) {
            $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                substr($encrypted, $size),
                'administration.totp:' . $id,
                substr($encrypted, 0, $size),
                $key
            );
            if ($plaintext !== false) {
                $seeds = json_decode($plaintext, true);
                $seed = $seeds[$pending ? 'pending' : 'active'] ?? null;
                if (\is_string($seed) && $seed !== '') {
                    return $seed;
                }
            }
        }

        throw ApiException::mfaChallenge('mfa_unavailable');
    }

    private function key(): string
    {
        $this->ensureAvailable();

        return Hasher::hashSecretBinary('admin-auth:' . $this->appSecret);
    }
}
