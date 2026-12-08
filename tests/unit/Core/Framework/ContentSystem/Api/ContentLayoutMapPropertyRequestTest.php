<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\ContentLayoutMapPropertyRequest;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentLayoutMapPropertyRequest::class)]
class ContentLayoutMapPropertyRequestTest extends TestCase
{
    public function testTargetCarriesTheExpectedHeadRevisionId(): void
    {
        $source = ['type' => 'root', 'id' => 'product', 'path' => 'name'];
        $request = new ContentLayoutMapPropertyRequest('element-1', 'text', $source, expectedHeadRevisionId: '0123456789abcdef0123456789abcdef');

        static::assertSame('0123456789abcdef0123456789abcdef', $request->target()->expectedHeadRevisionId);
    }
}
