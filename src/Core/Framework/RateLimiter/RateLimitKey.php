<?php declare(strict_types=1);

namespace Shopware\Core\Framework\RateLimiter;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * @internal
 */
#[Package('framework')]
final class RateLimitKey
{
    public static function getNetworkKey(?string $ip): string
    {
        return $ip === null || $ip === '' ? '' : IpUtils::anonymize($ip, 0, 8);
    }

    public static function getIdentifierKey(string $value): string
    {
        // Compare primary weights independently of the server locale. Only the limiter
        // groups equivalent spellings; authentication still receives the original input.
        $collator = new \Collator('root');
        $collator->setStrength(\Collator::PRIMARY);
        $value = mb_trim($value);

        // getSortKey() encodes the collation weights as bytes, giving equivalent spellings the same binary key.
        $key = $collator->getSortKey($value);
        if ($key === false) {
            return bin2hex(mb_strtolower($value));
        }

        return bin2hex($key);
    }
}
