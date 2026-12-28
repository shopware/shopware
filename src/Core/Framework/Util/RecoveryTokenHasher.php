<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Util;

use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;

/**
 * Derives the fingerprint that is stored for a one-time recovery token.
 *
 * The fingerprint is an HMAC-SHA256 digest keyed with the application secret, so neither reading
 * nor writing the database is enough to obtain or forge a redeemable token. It is deterministic,
 * so a stored row can still be found by fingerprinting the token the user submits.
 *
 * Every instance is bound to one purpose, such as the entity name of the table the fingerprint is
 * stored in. Two tokens fingerprinted for different purposes never produce the same value, so a
 * stored fingerprint cannot be redeemed under another purpose.
 *
 * @internal
 */
#[Package('framework')]
final class RecoveryTokenHasher
{
    private const ALGORITHM = 'sha256';

    public function __construct(
        #[\SensitiveParameter]
        private readonly string $secret,
        private readonly string $purpose,
    ) {
    }

    public function fingerprint(#[\SensitiveParameter] string $token): string
    {
        // @deprecated tag:v6.8.0 - remove the condition, the stored value is always the fingerprint
        if (!Feature::isActive('v6.8.0.0')) {
            return $token;
        }

        return hash_hmac(self::ALGORITHM, $this->purpose . '|' . $token, $this->secret);
    }
}
