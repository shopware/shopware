<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\TwigControllerAllowlist;
use Shopware\Core\Framework\Api\Controller\ApiController;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Profiling\Controller\ProfilerController;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TwigControllerAllowlist::class)]
class TwigControllerAllowlistTest extends TestCase
{
    public function testNormalizesTheAllowlistAndTheCheckedController(): void
    {
        $allowed = ProfilerController::class . '::explainAction';
        $allowlist = new TwigControllerAllowlist(['\\' . $allowed, '\\' . $allowed]);

        static::assertTrue($allowlist->allows($allowed));
        static::assertTrue($allowlist->allows('\\' . $allowed));
        static::assertFalse($allowlist->allows(ApiController::class . '::clone'));
        static::assertSame($allowed, $allowlist->normalize('\\' . $allowed));
    }
}
