<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\SecretStore;

use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
final class SecretCipher
{
    private const VERSION = "\x01";

    public readonly string $currentId;

    /**
     * @var array<string, string>
     */
    private array $keys = [];

    public function __construct(
        #[\SensitiveParameter]
        string $appSecret,
        #[\SensitiveParameter]
        ?string $current = null,
        #[\SensitiveParameter]
        ?string $previous = null,
        #[\SensitiveParameter]
        ?string $previousAppSecret = null,
    ) {
        $this->currentId = $this->register($current === null ? $appSecret : $this->decode($current));
        if ($previous !== null) {
            $this->register($this->decode($previous));
        }
        if ($previousAppSecret !== null) {
            $this->register($previousAppSecret);
        }
    }

    public function encrypt(string $purpose, string $owner, #[\SensitiveParameter] string $value): string
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $value,
            $this->context($purpose, $owner, $this->currentId),
            $nonce,
            $this->derive($purpose, $this->currentId)
        );

        return self::VERSION . $nonce . $ciphertext;
    }

    public function decrypt(string $purpose, string $owner, string $keyId, string $ciphertext): string
    {
        $size = \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if (!isset($this->keys[$keyId]) || !str_starts_with($ciphertext, self::VERSION) || \strlen($ciphertext) < 1 + $size + \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
            throw AdapterException::secretAuthenticationFailed();
        }

        $value = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($ciphertext, 1 + $size),
            $this->context($purpose, $owner, $keyId),
            substr($ciphertext, 1, $size),
            $this->derive($purpose, $keyId)
        );
        if ($value === false) {
            throw AdapterException::secretAuthenticationFailed();
        }

        return $value;
    }

    private function register(#[\SensitiveParameter] string $root): string
    {
        if (\strlen($root) < 32) {
            throw AdapterException::invalidSecretKey();
        }
        $id = hash_hkdf('sha256', $root, 32, 'shopware:secret-store:key-id');
        $this->keys[$id] = $root;

        return $id;
    }

    private function decode(#[\SensitiveParameter] string $encoded): string
    {
        $key = base64_decode($encoded, true);
        if ($key === false || \strlen($key) !== 32) {
            throw AdapterException::invalidSecretKey();
        }

        return $key;
    }

    private function derive(string $purpose, string $id): string
    {
        return hash_hkdf('sha256', $this->keys[$id], 32, 'shopware:secret-store:v1:' . $purpose);
    }

    private function context(string $purpose, string $owner, string $keyId): string
    {
        return self::VERSION . $keyId . \pack('N', \strlen($purpose)) . $purpose . $owner;
    }
}
