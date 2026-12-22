<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Overview;

use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * What one page of the Layout overview lists, see {@see LayoutOverviewLoader}.
 *
 * The list starts from a workspace, from a label or from a view. The search and the filters narrow it down: two values
 * of one filter list the items that match one of them, two different filters list only the items that match both.
 * Without a sort field, the list has the sort order of its view.
 *
 * Each id is a lower-case hexadecimal UUID. An id that names no workspace, label or item is ignored like the id of one
 * that a user deleted, but an id of any other format, a page below 1, a limit outside 1 to {@see self::MAX_LIMIT},
 * and a view, kind, status, sort field or direction that this class or {@see LayoutOverviewKind} does not name are
 * rejected: the loader neither corrects nor drops a value of the query.
 *
 * @internal
 */
#[Package('framework')]
final readonly class LayoutOverviewQuery
{
    public const VIEW_ALL = 'all';

    public const VIEW_UNUSED = 'unused';

    /**
     * The statuses of an item, in the order the sort by status puts them.
     */
    public const STATUSES = [LayoutOverviewLoader::STATUS_PUBLISHED, LayoutOverviewLoader::STATUS_UNPUBLISHED_CHANGES];

    public const SORT_NAME = 'name';

    public const SORT_KIND = 'kind';

    public const SORT_STATUS = 'status';

    public const SORT_LAST_EDIT = 'lastEdit';

    public const SORT_USAGE = 'usage';

    public const SORT_FIELDS = [self::SORT_NAME, self::SORT_KIND, self::SORT_STATUS, self::SORT_LAST_EDIT, self::SORT_USAGE];

    public const DIRECTION_ASC = 'asc';

    public const DIRECTION_DESC = 'desc';

    public const DIRECTIONS = [self::DIRECTION_ASC, self::DIRECTION_DESC];

    /**
     * The days the filter `recent` looks back.
     */
    public const RECENT_DAYS = 7;

    /**
     * The most items on one page.
     */
    public const MAX_LIMIT = 100;

    /**
     * The most ids one list of a request of the Overview has: the layouts that get or lose a label, the products or
     * categories that get or lose a template, and the sales channels of a new page. The Overview selects at most this
     * many items, so a selection fits into one request, and a request names no more rows than its statements should
     * read and lock at once.
     */
    public const MAX_IDS_PER_LIST = 500;

    /**
     * @param string $view one of {@see self::views()}
     * @param string|null $workspaceId the workspace whose items the list has; a workspace that does not exist lists all items
     * @param string|null $labelId the label whose items the list has, when no workspace is given; a label that does not exist lists all items
     * @param list<string> $kinds each one of {@see LayoutOverviewKind::values()}
     * @param list<string> $statuses each one of {@see self::STATUSES}
     * @param list<string> $labelIds the items that have one of these labels; a label that does not exist is no filter
     * @param string|null $sort one of {@see self::SORT_FIELDS}, or `null` for the sort order of the view
     * @param string|null $direction one of {@see self::DIRECTIONS}; `asc` when `$sort` is given without it
     * @param string|null $selectedId the selected item, which the page answers when the list has it
     * @param bool $showSelected the page is the one with the selected item, when the list has it
     *
     * @throws ContentSystemException when an id has not the format of an id, the page or the limit is out of range,
     *                                or a view, kind, status, sort field or direction is none of its values
     */
    public function __construct(
        public string $view = self::VIEW_ALL,
        public ?string $workspaceId = null,
        public ?string $labelId = null,
        public string $term = '',
        public array $kinds = [],
        public array $statuses = [],
        public bool $recent = false,
        public bool $unused = false,
        public bool $inWorkspace = false,
        public array $labelIds = [],
        public ?string $sort = null,
        public ?string $direction = null,
        public int $page = 1,
        public int $limit = 25,
        public ?string $selectedId = null,
        public bool $showSelected = false,
    ) {
        if ($page < 1) {
            throw ContentSystemException::invalidLayoutOverviewQuery('page', (string) $page);
        }

        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw ContentSystemException::invalidLayoutOverviewQuery('limit', (string) $limit);
        }

        $ids = ['workspaceId' => $workspaceId, 'labelId' => $labelId, 'selectedId' => $selectedId];
        foreach ($labelIds as $index => $labelIdOfFilter) {
            $ids['labelIds.' . $index] = $labelIdOfFilter;
        }

        foreach ($ids as $field => $id) {
            if ($id !== null && !Uuid::isValid($id)) {
                throw ContentSystemException::invalidLayoutOverviewQuery($field, $id);
            }
        }

        $choices = ['view' => [$view, self::views()], 'sort' => [$sort, self::SORT_FIELDS], 'direction' => [$direction, self::DIRECTIONS]];
        foreach ($kinds as $index => $kind) {
            $choices['kinds.' . $index] = [$kind, LayoutOverviewKind::values()];
        }
        foreach ($statuses as $index => $status) {
            $choices['statuses.' . $index] = [$status, self::STATUSES];
        }

        foreach ($choices as $field => [$value, $allowed]) {
            if ($value !== null && !\in_array($value, $allowed, true)) {
                throw ContentSystemException::invalidLayoutOverviewQuery($field, $value);
            }
        }
    }

    /**
     * @return list<string> All, a view for each kind, and Unused
     */
    public static function views(): array
    {
        return [self::VIEW_ALL, ...LayoutOverviewKind::values(), self::VIEW_UNUSED];
    }
}
