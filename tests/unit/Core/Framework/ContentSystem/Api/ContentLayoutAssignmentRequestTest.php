<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\ContentLayoutAssignmentRequest;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewQuery;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentLayoutAssignmentRequest::class)]
class ContentLayoutAssignmentRequestTest extends TestCase
{
    private const PRODUCT_ID = '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3b';

    private const OTHER_PRODUCT_ID = '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3c';

    #[DataProvider('validRequestProvider')]
    #[TestDox('accepts $_dataName')]
    public function testAcceptsAValidRequest(ContentLayoutAssignmentRequest $request): void
    {
        static::assertSame([], $this->validate($request));
    }

    /**
     * @return iterable<string, array{ContentLayoutAssignmentRequest}>
     */
    public static function validRequestProvider(): iterable
    {
        yield 'an empty body' => [new ContentLayoutAssignmentRequest()];
        yield 'entities that get the template' => [new ContentLayoutAssignmentRequest(assign: [self::PRODUCT_ID, self::OTHER_PRODUCT_ID])];
        yield 'entities whose assignment ends' => [new ContentLayoutAssignmentRequest(unassign: [self::PRODUCT_ID, self::OTHER_PRODUCT_ID])];
        yield 'one entity that gets the template and another whose assignment ends' => [new ContentLayoutAssignmentRequest([self::PRODUCT_ID], [self::OTHER_PRODUCT_ID])];
        yield 'the most entities a list has in each list' => [new ContentLayoutAssignmentRequest(self::createIds(1, LayoutOverviewQuery::MAX_IDS_PER_LIST), self::createIds(LayoutOverviewQuery::MAX_IDS_PER_LIST + 1, LayoutOverviewQuery::MAX_IDS_PER_LIST))];
    }

    #[DataProvider('invalidRequestProvider')]
    #[TestDox('rejects $_dataName')]
    public function testRejectsAnInvalidRequest(ContentLayoutAssignmentRequest $request, string $propertyPath): void
    {
        static::assertSame([$propertyPath], $this->validate($request));
    }

    /**
     * @return iterable<string, array{ContentLayoutAssignmentRequest, string}>
     */
    public static function invalidRequestProvider(): iterable
    {
        yield 'an id to assign that is no id' => [new ContentLayoutAssignmentRequest(assign: [self::PRODUCT_ID, 'summer-shirt']), 'assign[1]'];
        yield 'an id to assign in upper case' => [new ContentLayoutAssignmentRequest(assign: [strtoupper(self::PRODUCT_ID)]), 'assign[0]'];
        yield 'an id to assign that is named twice' => [new ContentLayoutAssignmentRequest(assign: [self::PRODUCT_ID, self::PRODUCT_ID]), 'assign'];
        yield 'an id to unassign that is no id' => [new ContentLayoutAssignmentRequest(unassign: ['summer-shirt']), 'unassign[0]'];
        yield 'an id to unassign that is named twice' => [new ContentLayoutAssignmentRequest(unassign: [self::PRODUCT_ID, self::PRODUCT_ID]), 'unassign'];
        yield 'an id that is assigned and unassigned' => [new ContentLayoutAssignmentRequest([self::PRODUCT_ID, self::OTHER_PRODUCT_ID], [self::OTHER_PRODUCT_ID]), 'unassign'];
        yield 'more ids to assign than a list has' => [new ContentLayoutAssignmentRequest(assign: self::createIds(1, LayoutOverviewQuery::MAX_IDS_PER_LIST + 1)), 'assign'];
        yield 'more ids to unassign than a list has' => [new ContentLayoutAssignmentRequest(unassign: self::createIds(1, LayoutOverviewQuery::MAX_IDS_PER_LIST + 1)), 'unassign'];
    }

    public function testIgnoresValuesThatAreNoTextWhenItComparesTheLists(): void
    {
        /** @phpstan-ignore argument.type, argument.type (values that are no text are the input under test) */
        $request = new ContentLayoutAssignmentRequest([1], [1]);

        static::assertSame(['assign[0]', 'unassign[0]'], array_values(array_unique($this->validate($request))));
    }

    /**
     * @return list<string> as many different ids, numbered from `$first`
     */
    private static function createIds(int $first, int $count): array
    {
        return array_map(static fn (int $number): string => str_pad(dechex($number), 32, '0', \STR_PAD_LEFT), range($first, $first + $count - 1));
    }

    /**
     * @return list<string> the property path of each violation
     */
    private function validate(ContentLayoutAssignmentRequest $request): array
    {
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($request);

        return array_map(static fn (int $index): string => $violations->get($index)->getPropertyPath(), array_keys(iterator_to_array($violations)));
    }
}
