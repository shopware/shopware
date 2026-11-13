<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Util;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\RecoveryTokenHasher;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(RecoveryTokenHasher::class)]
class RecoveryTokenHasherTest extends TestCase
{
    private const TOKEN = 'Ynp1oKlXNlLRnjTHVCXBSLnFmQCLLbNe';

    public function testSameInputProducesSameDigest(): void
    {
        $hasher = new RecoveryTokenHasher('secret');

        static::assertSame(
            $hasher->hash('customer_recovery', self::TOKEN),
            $hasher->hash('customer_recovery', self::TOKEN),
        );
    }

    public function testDigestIsStable(): void
    {
        // a changed algorithm or purpose layout would invalidate every stored row
        static::assertSame(
            '1839171e6cf7ff89a3961b92ba663ea1bb62e42272347e765a0b2da8d90e3501',
            (new RecoveryTokenHasher('secret'))->hash('customer_recovery', self::TOKEN),
        );
    }

    public function testDigestIsSixtyFourLowercaseHexCharacters(): void
    {
        $digest = (new RecoveryTokenHasher('secret'))->hash('customer_recovery', self::TOKEN);

        static::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $digest);
    }

    public function testDigestDoesNotContainTheToken(): void
    {
        $digest = (new RecoveryTokenHasher('secret'))->hash('customer_recovery', self::TOKEN);

        static::assertStringNotContainsString(self::TOKEN, $digest);
    }

    public function testDigestDiffersByPurpose(): void
    {
        $hasher = new RecoveryTokenHasher('secret');

        static::assertNotSame(
            $hasher->hash('user_recovery', self::TOKEN),
            $hasher->hash('customer_recovery', self::TOKEN),
        );
    }

    public function testDigestDiffersBySecret(): void
    {
        static::assertNotSame(
            (new RecoveryTokenHasher('secret-a'))->hash('user_recovery', self::TOKEN),
            (new RecoveryTokenHasher('secret-b'))->hash('user_recovery', self::TOKEN),
        );
    }

    public function testDigestDiffersByToken(): void
    {
        $hasher = new RecoveryTokenHasher('secret');

        static::assertNotSame(
            $hasher->hash('user_recovery', self::TOKEN),
            $hasher->hash('user_recovery', 'other-token'),
        );
    }
}
