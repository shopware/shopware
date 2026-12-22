<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\ContentLayoutLiveRevisionsRequest;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentLayoutLiveRevisionsRequest::class)]
class ContentLayoutLiveRevisionsRequestTest extends TestCase
{
    #[TestDox('accepts several layout ids')]
    public function testAcceptsSeveralIds(): void
    {
        static::assertCount(0, $this->validate([Uuid::randomHex(), Uuid::randomHex()]));
    }

    /**
     * @param list<mixed> $ids
     */
    #[DataProvider('invalidIdsProvider')]
    #[TestDox('rejects $_dataName')]
    public function testRejectsInvalidIds(array $ids, string $propertyPath): void
    {
        $violations = $this->validate($ids);

        static::assertCount(1, $violations);
        static::assertSame($propertyPath, $violations->get(0)->getPropertyPath());
    }

    /**
     * @return iterable<string, array{list<mixed>, string}>
     */
    public static function invalidIdsProvider(): iterable
    {
        yield 'a request naming no layout' => [[], 'ids'];
        yield 'a null id' => [[null], 'ids[0]'];
        yield 'an id that is no UUID' => [[Uuid::randomHex(), 'not-a-uuid'], 'ids[1]'];
        yield 'an upper-case id, which no layout id matches' => [[str_repeat('A', 32)], 'ids[0]'];
    }

    /**
     * @param list<mixed> $ids
     */
    private function validate(array $ids): ConstraintViolationListInterface
    {
        return Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate(new ContentLayoutLiveRevisionsRequest($ids));
    }
}
