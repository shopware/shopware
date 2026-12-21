<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\ContentLayoutMapPropertyRequest;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Validation;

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
        static::assertSame('root', $request->scope);
    }

    public function testAcceptsTheItemScope(): void
    {
        $request = new ContentLayoutMapPropertyRequest('element-1', 'text', [], scope: 'item');

        static::assertCount(0, Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($request));
        static::assertSame('item', $request->scope);
    }

    public function testRejectsAScopeAMappingCannotHave(): void
    {
        $request = new ContentLayoutMapPropertyRequest('element-1', 'text', [], scope: 'parent');
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($request);

        static::assertCount(1, $violations);
        static::assertSame('scope', $violations->get(0)->getPropertyPath());
    }
}
