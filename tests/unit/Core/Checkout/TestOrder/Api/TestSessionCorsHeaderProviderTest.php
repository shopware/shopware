<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\TestOrder\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\TestOrder\Api\TestSessionCorsHeaderProvider;
use Shopware\Core\Framework\Api\Cors\CorsHeaders;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TestSessionCorsHeaderProvider::class)]
class TestSessionCorsHeaderProviderTest extends TestCase
{
    public function testAllowsTheTestSessionHeaderWithoutExposingIt(): void
    {
        $headers = new CorsHeaders();

        (new TestSessionCorsHeaderProvider())->provide($headers);

        static::assertSame(['sw-test-session'], $headers->getAllowed());
        static::assertSame([], $headers->getExposed());
    }
}
