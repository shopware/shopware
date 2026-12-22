<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\ContentLayoutLabelAssignRequest;
use Shopware\Core\Framework\ContentSystem\Api\ContentLayoutLabelRequest;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewQuery;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentLayoutLabelAssignRequest::class)]
class ContentLayoutLabelAssignRequestTest extends TestCase
{
    private const LAYOUT_ID = '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3b';

    private const OTHER_LAYOUT_ID = '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3c';

    private const LABEL_ID = '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3e';

    #[DataProvider('validRequestProvider')]
    #[TestDox('accepts $_dataName')]
    public function testAcceptsAValidRequest(ContentLayoutLabelAssignRequest $request): void
    {
        static::assertSame([], $this->validate($request));
    }

    /**
     * @return iterable<string, array{ContentLayoutLabelAssignRequest}>
     */
    public static function validRequestProvider(): iterable
    {
        yield 'a label that exists for one layout' => [new ContentLayoutLabelAssignRequest([self::LAYOUT_ID], self::LABEL_ID)];
        yield 'a label that exists for more than one layout' => [new ContentLayoutLabelAssignRequest([self::LAYOUT_ID, self::OTHER_LAYOUT_ID], self::LABEL_ID)];
        yield 'a new label for one layout' => [new ContentLayoutLabelAssignRequest([self::LAYOUT_ID], label: new ContentLayoutLabelRequest('Summer', 'yellow'))];
        yield 'a label for the most layouts a list has' => [new ContentLayoutLabelAssignRequest(self::createIds(LayoutOverviewQuery::MAX_IDS_PER_LIST), self::LABEL_ID)];
    }

    #[DataProvider('invalidRequestProvider')]
    #[TestDox('rejects $_dataName')]
    public function testRejectsAnInvalidRequest(ContentLayoutLabelAssignRequest $request, string $propertyPath): void
    {
        static::assertSame([$propertyPath], $this->validate($request));
    }

    /**
     * @return iterable<string, array{ContentLayoutLabelAssignRequest, string}>
     */
    public static function invalidRequestProvider(): iterable
    {
        yield 'neither a label that exists nor a new label' => [new ContentLayoutLabelAssignRequest([self::LAYOUT_ID]), 'labelId'];
        yield 'a label that exists together with a new label' => [new ContentLayoutLabelAssignRequest([self::LAYOUT_ID], self::LABEL_ID, new ContentLayoutLabelRequest('Summer', 'yellow')), 'labelId'];
        yield 'a label id that is no id' => [new ContentLayoutLabelAssignRequest([self::LAYOUT_ID], 'legal'), 'labelId'];
        yield 'a label id in upper case' => [new ContentLayoutLabelAssignRequest([self::LAYOUT_ID], strtoupper(self::LABEL_ID)), 'labelId'];
        yield 'a new label with a blank name' => [new ContentLayoutLabelAssignRequest([self::LAYOUT_ID], label: new ContentLayoutLabelRequest(' ', 'yellow')), 'label.name'];
        yield 'a new label with a colour that is not in the palette' => [new ContentLayoutLabelAssignRequest([self::LAYOUT_ID], label: new ContentLayoutLabelRequest('Summer', 'blue')), 'label.color'];
        yield 'an empty list of layouts' => [new ContentLayoutLabelAssignRequest([], self::LABEL_ID), 'layoutIds'];
        yield 'a layout id that is no id' => [new ContentLayoutLabelAssignRequest(['summer-sale'], self::LABEL_ID), 'layoutIds[0]'];
        yield 'a layout that is named twice' => [new ContentLayoutLabelAssignRequest([self::LAYOUT_ID, self::LAYOUT_ID], self::LABEL_ID), 'layoutIds'];
        yield 'more layouts than a list has' => [new ContentLayoutLabelAssignRequest(self::createIds(LayoutOverviewQuery::MAX_IDS_PER_LIST + 1), self::LABEL_ID), 'layoutIds'];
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
    private function validate(ContentLayoutLabelAssignRequest $request): array
    {
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($request);

        return array_map(static fn (int $index): string => $violations->get($index)->getPropertyPath(), array_keys(iterator_to_array($violations)));
    }
}
