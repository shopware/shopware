<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\ContentLayoutOverviewRequest;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewQuery;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentLayoutOverviewRequest::class)]
class ContentLayoutOverviewRequestTest extends TestCase
{
    private const WORKSPACE_ID = '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3b';

    private const LABEL_ID = '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3c';

    private const LAYOUT_ID = '0188fa1b2c3d4e5f6a7b8c9d0e1f2a3d';

    #[DataProvider('validRequestProvider')]
    #[TestDox('accepts $_dataName')]
    public function testAcceptsAValidRequest(ContentLayoutOverviewRequest $request): void
    {
        static::assertSame([], $this->validate($request));
    }

    /**
     * @return iterable<string, array{ContentLayoutOverviewRequest}>
     */
    public static function validRequestProvider(): iterable
    {
        yield 'an empty body' => [new ContentLayoutOverviewRequest()];
        yield 'the unused items' => [new ContentLayoutOverviewRequest(view: 'unused')];
        yield 'the pages of a workspace' => [new ContentLayoutOverviewRequest(view: 'landing_page', workspaceId: self::WORKSPACE_ID)];
        yield 'the items of a label' => [new ContentLayoutOverviewRequest(labelId: self::LABEL_ID)];
        yield 'a search of 255 characters' => [new ContentLayoutOverviewRequest(term: str_repeat('a', 255))];
        yield 'every filter' => [new ContentLayoutOverviewRequest(
            kinds: ['product', 'category', 'landing_page'],
            statuses: ['published', 'unpublished_changes'],
            recent: true,
            unused: true,
            inWorkspace: true,
            labelIds: [self::LABEL_ID],
        )];
        yield 'a sort field with a direction' => [new ContentLayoutOverviewRequest(sort: 'usage', direction: 'desc')];
        yield 'a sort field without a direction' => [new ContentLayoutOverviewRequest(sort: 'lastEdit')];
        yield 'the most items on one page' => [new ContentLayoutOverviewRequest(page: 3, limit: LayoutOverviewQuery::MAX_LIMIT)];
        yield 'the page of the selected item' => [new ContentLayoutOverviewRequest(selectedId: self::LAYOUT_ID, showSelected: true)];
    }

    #[DataProvider('invalidRequestProvider')]
    #[TestDox('rejects $_dataName')]
    public function testRejectsAnInvalidRequest(ContentLayoutOverviewRequest $request, string $propertyPath): void
    {
        static::assertSame([$propertyPath], $this->validate($request));
    }

    /**
     * @return iterable<string, array{ContentLayoutOverviewRequest, string}>
     */
    public static function invalidRequestProvider(): iterable
    {
        yield 'a view that does not exist' => [new ContentLayoutOverviewRequest(view: 'pages'), 'view'];
        yield 'a workspace id that is no id' => [new ContentLayoutOverviewRequest(workspaceId: 'summer'), 'workspaceId'];
        yield 'a workspace id in upper case' => [new ContentLayoutOverviewRequest(workspaceId: strtoupper(self::WORKSPACE_ID)), 'workspaceId'];
        yield 'a label id that is no id' => [new ContentLayoutOverviewRequest(labelId: 'legal'), 'labelId'];
        yield 'a search longer than 255 characters' => [new ContentLayoutOverviewRequest(term: str_repeat('a', 256)), 'term'];
        yield 'a kind that does not exist' => [new ContentLayoutOverviewRequest(kinds: ['product', 'blog']), 'kinds[1]'];
        yield 'a status that does not exist' => [new ContentLayoutOverviewRequest(statuses: ['draft']), 'statuses[0]'];
        yield 'a label of the filter that is no id' => [new ContentLayoutOverviewRequest(labelIds: [self::LABEL_ID, 'legal']), 'labelIds[1]'];
        yield 'a sort field that does not exist' => [new ContentLayoutOverviewRequest(sort: 'createdAt'), 'sort'];
        yield 'a sort direction that is neither asc nor desc' => [new ContentLayoutOverviewRequest(sort: 'name', direction: 'ASC'), 'direction'];
        yield 'a page below 1' => [new ContentLayoutOverviewRequest(page: 0), 'page'];
        yield 'a limit below 1' => [new ContentLayoutOverviewRequest(limit: 0), 'limit'];
        yield 'a limit above the most items on one page' => [new ContentLayoutOverviewRequest(limit: LayoutOverviewQuery::MAX_LIMIT + 1), 'limit'];
        yield 'a selected item id that is no id' => [new ContentLayoutOverviewRequest(selectedId: 'summer-sale'), 'selectedId'];
    }

    public function testEmptyBodyListsTheFirstPageOfAll(): void
    {
        static::assertEquals(new LayoutOverviewQuery(), (new ContentLayoutOverviewRequest())->toQuery());
    }

    public function testQueryHasEveryValueOfTheBody(): void
    {
        $request = new ContentLayoutOverviewRequest(
            view: 'category',
            workspaceId: self::WORKSPACE_ID,
            labelId: self::LABEL_ID,
            term: 'sale',
            kinds: ['category'],
            statuses: ['unpublished_changes'],
            recent: true,
            unused: true,
            inWorkspace: true,
            labelIds: [self::LABEL_ID],
            sort: 'name',
            direction: 'desc',
            page: 2,
            limit: 10,
            selectedId: self::LAYOUT_ID,
            showSelected: true,
        );

        static::assertEquals(new LayoutOverviewQuery(
            view: 'category',
            workspaceId: self::WORKSPACE_ID,
            labelId: self::LABEL_ID,
            term: 'sale',
            kinds: ['category'],
            statuses: ['unpublished_changes'],
            recent: true,
            unused: true,
            inWorkspace: true,
            labelIds: [self::LABEL_ID],
            sort: 'name',
            direction: 'desc',
            page: 2,
            limit: 10,
            selectedId: self::LAYOUT_ID,
            showSelected: true,
        ), $request->toQuery());
    }

    /**
     * @return list<string> the property path of each violation
     */
    private function validate(ContentLayoutOverviewRequest $request): array
    {
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($request);

        return array_map(static fn (int $index): string => $violations->get($index)->getPropertyPath(), array_keys(iterator_to_array($violations)));
    }
}
