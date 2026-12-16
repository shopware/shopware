<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\RateLimiter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\RateLimiter\RateLimitKey;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(RateLimitKey::class)]
class RateLimitKeyTest extends TestCase
{
    public function testIdentifierGroupsEquivalentSpellings(): void
    {
        $key = RateLimitKey::getIdentifier('jose@example.com');
        static::assertSame($key, RateLimitKey::getIdentifier(' José@Example.com '));
        static::assertSame($key, RateLimitKey::getIdentifier("Jose\u{0301}@example.com"));
        static::assertSame($key, RateLimitKey::getIdentifier("Jo\u{200B}se@example.com"));
        static::assertNotSame($key, RateLimitKey::getIdentifier('joe@example.com'));
    }

    public function testNetwork(): void
    {
        static::assertSame('', RateLimitKey::getNetwork(null));
        static::assertSame('192.0.2.1', RateLimitKey::getNetwork('192.0.2.1'));
        static::assertSame('2001:db8:1:2::', RateLimitKey::getNetwork('2001:db8:1:2::12'));
        static::assertNotSame(RateLimitKey::getNetwork('2001:db8:1:2::1'), RateLimitKey::getNetwork('2001:db8:1:3::1'));
    }
}
