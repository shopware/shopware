<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Overview;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewKind;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewQuery;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(LayoutOverviewQuery::class)]
class LayoutOverviewQueryTest extends TestCase
{
    #[TestDox('keeps ids that name nothing, because the loader ignores them like the ids of deleted rows')]
    public function testKeepsWellFormedIds(): void
    {
        $ids = [Uuid::randomHex(), Uuid::randomHex(), Uuid::randomHex(), Uuid::randomHex()];

        $query = new LayoutOverviewQuery(
            workspaceId: $ids[0],
            labelId: $ids[1],
            labelIds: [$ids[2]],
            page: 3,
            limit: LayoutOverviewQuery::MAX_LIMIT,
            selectedId: $ids[3],
        );

        static::assertSame([$ids[0], $ids[1], [$ids[2]], 3, 100, $ids[3]], [
            $query->workspaceId,
            $query->labelId,
            $query->labelIds,
            $query->page,
            $query->limit,
            $query->selectedId,
        ]);
    }

    #[TestDox('keeps each view, kind, status, sort field and direction it names')]
    public function testKeepsTheValuesItNames(): void
    {
        foreach (LayoutOverviewQuery::views() as $view) {
            static::assertSame($view, (new LayoutOverviewQuery(view: $view))->view);
        }

        $query = new LayoutOverviewQuery(kinds: LayoutOverviewKind::values(), statuses: LayoutOverviewQuery::STATUSES);
        static::assertSame([LayoutOverviewKind::values(), LayoutOverviewQuery::STATUSES], [$query->kinds, $query->statuses]);

        foreach (LayoutOverviewQuery::SORT_FIELDS as $sort) {
            foreach (LayoutOverviewQuery::DIRECTIONS as $direction) {
                $query = new LayoutOverviewQuery(sort: $sort, direction: $direction);
                static::assertSame([$sort, $direction], [$query->sort, $query->direction]);
            }
        }
    }

    /**
     * @return iterable<string, array{\Closure(): LayoutOverviewQuery, string, string}>
     */
    public static function invalidQueryProvider(): iterable
    {
        yield 'a page below 1' => [static fn (): LayoutOverviewQuery => new LayoutOverviewQuery(page: 0), 'page', '0'];
        yield 'a limit below 1' => [static fn (): LayoutOverviewQuery => new LayoutOverviewQuery(limit: 0), 'limit', '0'];
        yield 'a limit above the most items of a page' => [static fn (): LayoutOverviewQuery => new LayoutOverviewQuery(limit: 101), 'limit', '101'];
        yield 'a workspace id that is no id' => [static fn (): LayoutOverviewQuery => new LayoutOverviewQuery(workspaceId: 'spring'), 'workspaceId', 'spring'];
        yield 'a label id that is no id' => [static fn (): LayoutOverviewQuery => new LayoutOverviewQuery(labelId: 'legal'), 'labelId', 'legal'];
        yield 'a label filter with an id that is no id' => [static fn (): LayoutOverviewQuery => new LayoutOverviewQuery(labelIds: [str_repeat('a', 32), 'no id']), 'labelIds.1', 'no id'];
        yield 'an upper-case selected id' => [static fn (): LayoutOverviewQuery => new LayoutOverviewQuery(selectedId: str_repeat('A', 32)), 'selectedId', str_repeat('A', 32)];
        yield 'a view that does not exist' => [static fn (): LayoutOverviewQuery => new LayoutOverviewQuery(view: 'drafts'), 'view', 'drafts'];
        yield 'a kind filter with a kind that does not exist' => [static fn (): LayoutOverviewQuery => new LayoutOverviewQuery(kinds: ['product', 'cms_page']), 'kinds.1', 'cms_page'];
        yield 'a status filter with a status that does not exist' => [static fn (): LayoutOverviewQuery => new LayoutOverviewQuery(statuses: ['draft']), 'statuses.0', 'draft'];
        yield 'a sort field that does not exist' => [static fn (): LayoutOverviewQuery => new LayoutOverviewQuery(sort: 'createdAt'), 'sort', 'createdAt'];
        yield 'an upper-case sort direction' => [static fn (): LayoutOverviewQuery => new LayoutOverviewQuery(sort: 'name', direction: 'DESC'), 'direction', 'DESC'];
    }

    /**
     * @param \Closure(): LayoutOverviewQuery $create
     */
    #[DataProvider('invalidQueryProvider')]
    #[TestDox('rejects $_dataName instead of listing a different page or a list without the filter')]
    public function testRejectsAnInvalidQuery(\Closure $create, string $field, string $value): void
    {
        $this->expectExceptionObject(ContentSystemException::invalidLayoutOverviewQuery($field, $value));

        $create();
    }
}
