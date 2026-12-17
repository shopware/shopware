<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Mfa;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Mfa\TotpAuthenticator;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TotpAuthenticator::class)]
class TotpAuthenticatorTest extends TestCase
{
    public function testEachSetupGeneratesANewSecretAndLocalQrCode(): void
    {
        $authenticator = new TotpAuthenticator();
        $first = $authenticator->create('test:account');
        $second = $authenticator->create('test:account');
        static::assertNotSame('', $first['secret']);
        static::assertNotSame($first['secret'], $second['secret']);
        static::assertStringStartsWith('data:image/svg+xml;base64,', $first['qr']);
        static::assertNotSame($first['qr'], $second['qr']);
    }

    public function testRfc6238SixDigitTruncationAndDrift(): void
    {
        $authenticator = new TotpAuthenticator();
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        foreach ([29, 59, 89] as $at) {
            static::assertSame(1, $authenticator->match($secret, '287082', $at, -1));
        }
        static::assertNull($authenticator->match($secret, '287082', 90, -1));
        static::assertNull($authenticator->match($secret, '287082', 59, 1));
        static::assertNull($authenticator->match($secret, '287082 ', 59, -1));
    }
}
