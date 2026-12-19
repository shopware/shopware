<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\ContentInlineMappingParseRequest;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentInlineMappingParseRequest::class)]
class ContentInlineMappingParseRequestTest extends TestCase
{
    /**
     * @param list<string> $expectedViolationPaths
     */
    #[DataProvider('revisionProvider')]
    public function testOnlyANegativeRevisionIsRejectedAtRevision(int $revision, array $expectedViolationPaths): void
    {
        $request = new ContentInlineMappingParseRequest('{{map:product.name}}', $revision);
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        $violations = $validator->validate($request);

        static::assertSame($expectedViolationPaths, array_map(
            static fn (ConstraintViolationInterface $violation): string => $violation->getPropertyPath(),
            iterator_to_array($violations, false),
        ));
    }

    /**
     * @return iterable<string, array{int, list<string>}>
     */
    public static function revisionProvider(): iterable
    {
        yield 'negative revision is rejected at revision' => [-1, ['revision']];
        yield 'initial revision is valid' => [0, []];
        yield 'later revision is valid' => [12, []];
    }
}
