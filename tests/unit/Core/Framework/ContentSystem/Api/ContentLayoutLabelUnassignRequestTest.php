<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\ContentLayoutLabelUnassignRequest;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewQuery;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentLayoutLabelUnassignRequest::class)]
class ContentLayoutLabelUnassignRequestTest extends TestCase
{
    private const LAYOUT_ID = '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3b';

    private const LABEL_ID = '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3e';

    #[TestDox('accepts a label and the layouts that lose it')]
    public function testAcceptsALabelAndItsLayouts(): void
    {
        static::assertSame([], $this->validate(new ContentLayoutLabelUnassignRequest(self::LABEL_ID, [self::LAYOUT_ID])));
    }

    #[TestDox('accepts the most layouts a list has')]
    public function testAcceptsTheMostLayoutsAListHas(): void
    {
        static::assertSame([], $this->validate(new ContentLayoutLabelUnassignRequest(self::LABEL_ID, self::createIds(LayoutOverviewQuery::MAX_IDS_PER_LIST))));
    }

    #[DataProvider('invalidRequestProvider')]
    #[TestDox('rejects $_dataName')]
    public function testRejectsAnInvalidRequest(ContentLayoutLabelUnassignRequest $request, string $propertyPath): void
    {
        static::assertSame([$propertyPath], $this->validate($request));
    }

    /**
     * @return iterable<string, array{ContentLayoutLabelUnassignRequest, string}>
     */
    public static function invalidRequestProvider(): iterable
    {
        yield 'a label id that is no id' => [new ContentLayoutLabelUnassignRequest('legal', [self::LAYOUT_ID]), 'labelId'];
        yield 'an empty list of layouts' => [new ContentLayoutLabelUnassignRequest(self::LABEL_ID, []), 'layoutIds'];
        yield 'a layout id that is no id' => [new ContentLayoutLabelUnassignRequest(self::LABEL_ID, ['summer-sale']), 'layoutIds[0]'];
        yield 'a layout that is named twice' => [new ContentLayoutLabelUnassignRequest(self::LABEL_ID, [self::LAYOUT_ID, self::LAYOUT_ID]), 'layoutIds'];
        yield 'more layouts than a list has' => [new ContentLayoutLabelUnassignRequest(self::LABEL_ID, self::createIds(LayoutOverviewQuery::MAX_IDS_PER_LIST + 1)), 'layoutIds'];
    }

    /**
     * @return list<string> as many different ids
     */
    private static function createIds(int $count): array
    {
        return array_map(static fn (int $number): string => str_pad(dechex($number), 32, '0', \STR_PAD_LEFT), range(1, $count));
    }

    /**
     * @return list<string> the property path of each violation
     */
    private function validate(ContentLayoutLabelUnassignRequest $request): array
    {
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($request);

        return array_map(static fn (int $index): string => $violations->get($index)->getPropertyPath(), array_keys(iterator_to_array($violations)));
    }
}
