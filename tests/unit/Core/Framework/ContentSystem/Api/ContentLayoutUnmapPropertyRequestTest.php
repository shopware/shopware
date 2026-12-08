<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\ContentLayoutUnmapPropertyRequest;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentLayoutUnmapPropertyRequest::class)]
class ContentLayoutUnmapPropertyRequestTest extends TestCase
{
    public function testTargetCarriesTheExpectedHeadRevisionId(): void
    {
        $expectedHeadRevisionId = Uuid::randomHex();
        $request = new ContentLayoutUnmapPropertyRequest('element-1', 'text', expectedHeadRevisionId: $expectedHeadRevisionId);

        static::assertSame($expectedHeadRevisionId, $request->target()->expectedHeadRevisionId);
    }
}
