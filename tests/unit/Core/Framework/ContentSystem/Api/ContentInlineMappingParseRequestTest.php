<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\ContentInlineMappingParseRequest;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentInlineMappingParseRequest::class)]
class ContentInlineMappingParseRequestTest extends TestCase
{
    public function testNegativeRevisionIsRejectedAtRevision(): void
    {
        $request = new ContentInlineMappingParseRequest('{{map:product.name}}', -1);
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        $violations = $validator->validate($request);

        static::assertCount(1, $violations);
        static::assertSame('revision', $violations->get(0)->getPropertyPath());
    }

    #[DataProvider('validRevisionProvider')]
    public function testNonNegativeRevisionIsValid(int $revision): void
    {
        $request = new ContentInlineMappingParseRequest('{{map:product.name}}', $revision);
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        $violations = $validator->validate($request);

        static::assertCount(0, $violations);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function validRevisionProvider(): iterable
    {
        yield 'initial revision is valid' => [0];
        yield 'later revision is valid' => [12];
    }
}
