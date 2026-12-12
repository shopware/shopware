<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Util;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\RecoveryTokenHasher;
use Shopware\Core\Test\Annotation\DisabledFeatures;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(RecoveryTokenHasher::class)]
class RecoveryTokenHasherTest extends TestCase
{
    private const TOKEN = 'Ynp1oKlXNlLRnjTHVCXBSLnFmQCLLbNe';

    public function testFingerprintIsStable(): void
    {
        // a changed algorithm or purpose layout would invalidate every stored row
        static::assertSame(
            '1839171e6cf7ff89a3961b92ba663ea1bb62e42272347e765a0b2da8d90e3501',
            (new RecoveryTokenHasher('secret', 'customer_recovery'))->fingerprint(self::TOKEN),
        );
    }

    public function testFingerprintDiffersByPurpose(): void
    {
        static::assertNotSame(
            (new RecoveryTokenHasher('secret', 'user_recovery'))->fingerprint(self::TOKEN),
            (new RecoveryTokenHasher('secret', 'customer_recovery'))->fingerprint(self::TOKEN),
        );
    }

    public function testFingerprintDiffersBySecret(): void
    {
        static::assertNotSame(
            (new RecoveryTokenHasher('secret-a', 'user_recovery'))->fingerprint(self::TOKEN),
            (new RecoveryTokenHasher('secret-b', 'user_recovery'))->fingerprint(self::TOKEN),
        );
    }

    /**
     * @deprecated tag:v6.8.0 - Removed with the plaintext storage of recovery tokens
     */
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testReturnsTheTokenItselfBeforeV68(): void
    {
        static::assertSame(self::TOKEN, (new RecoveryTokenHasher('secret', 'customer_recovery'))->fingerprint(self::TOKEN));
    }
}
