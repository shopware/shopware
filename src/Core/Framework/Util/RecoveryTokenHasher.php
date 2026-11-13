<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Util;

use Shopware\Core\Framework\Log\Package;

/**
 * Derives the value that is stored for a one-time recovery token.
 *
 * The digest is keyed with the application secret, so neither reading nor writing the database
 * is enough to obtain or forge a redeemable token. The digest is deterministic, so a stored row
 * can still be found by hashing the token the user submits.
 *
 * @internal
 */
#[Package('framework')]
final class RecoveryTokenHasher
{
    private const ALGORITHM = 'sha256';

    public function __construct(#[\SensitiveParameter] private readonly string $secret)
    {
    }

    /**
     * @param string $purpose a label that separates digests of different token kinds: two tokens hashed with
     *                        different purposes never produce the same digest, so a stored digest cannot be
     *                        redeemed under another purpose. Callers pass a stable identifier, such as the
     *                        entity name of the table the digest is stored in.
     */
    public function hash(string $purpose, #[\SensitiveParameter] string $token): string
    {
        return hash_hmac(self::ALGORITHM, $purpose . '|' . $token, $this->secret);
    }
}
