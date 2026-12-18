<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewKind;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewQuery;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of the overview action: which page of the Layout overview to list, see {@see LayoutOverviewQuery}. The body is
 * required, but every field is optional; an empty JSON object lists the first page of All. Each id is a lower-case
 * hexadecimal UUID. An id that names no workspace, label or item is ignored like the id of one that a user deleted.
 *
 * @internal
 */
#[Package('framework')]
final readonly class ContentLayoutOverviewRequest
{
    /**
     * @param list<string> $kinds
     * @param list<string> $statuses
     * @param list<string> $labelIds
     */
    public function __construct(
        #[Assert\Choice(callback: [LayoutOverviewQuery::class, 'views'])]
        public string $view = LayoutOverviewQuery::VIEW_ALL,
        #[Assert\Regex('/' . Uuid::VALID_PATTERN . '/D')]
        public ?string $workspaceId = null,
        #[Assert\Regex('/' . Uuid::VALID_PATTERN . '/D')]
        public ?string $labelId = null,
        #[Assert\Length(max: 255)]
        public string $term = '',
        #[Assert\All([new Assert\Type('string'), new Assert\Choice(callback: [LayoutOverviewKind::class, 'values'])])]
        public array $kinds = [],
        #[Assert\All([new Assert\Type('string'), new Assert\Choice(choices: LayoutOverviewQuery::STATUSES)])]
        public array $statuses = [],
        public bool $recent = false,
        public bool $unused = false,
        public bool $inWorkspace = false,
        #[Assert\All([new Assert\Type('string'), new Assert\Regex('/' . Uuid::VALID_PATTERN . '/D')])]
        public array $labelIds = [],
        #[Assert\Choice(choices: LayoutOverviewQuery::SORT_FIELDS)]
        public ?string $sort = null,
        #[Assert\Choice(choices: LayoutOverviewQuery::DIRECTIONS)]
        public ?string $direction = null,
        #[Assert\Positive]
        public int $page = 1,
        #[Assert\Range(min: 1, max: LayoutOverviewQuery::MAX_LIMIT)]
        public int $limit = 25,
        #[Assert\Regex('/' . Uuid::VALID_PATTERN . '/D')]
        public ?string $selectedId = null,
        public bool $showSelected = false,
    ) {
    }

    public function toQuery(): LayoutOverviewQuery
    {
        return new LayoutOverviewQuery(
            view: $this->view,
            workspaceId: $this->workspaceId,
            labelId: $this->labelId,
            term: $this->term,
            kinds: $this->kinds,
            statuses: $this->statuses,
            recent: $this->recent,
            unused: $this->unused,
            inWorkspace: $this->inWorkspace,
            labelIds: $this->labelIds,
            sort: $this->sort,
            direction: $this->direction,
            page: $this->page,
            limit: $this->limit,
            selectedId: $this->selectedId,
            showSelected: $this->showSelected,
        );
    }
}
