<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewQuery;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of the unassign action: the layouts that lose the label `labelId`, at most
 * {@see LayoutOverviewQuery::MAX_IDS_PER_LIST}.
 *
 * @internal
 */
#[Package('framework')]
final readonly class ContentLayoutLabelUnassignRequest
{
    /**
     * @param list<string> $layoutIds
     */
    public function __construct(
        #[Assert\Regex('/' . Uuid::VALID_PATTERN . '/D')]
        public string $labelId,
        #[Assert\NotBlank]
        #[Assert\Count(max: LayoutOverviewQuery::MAX_IDS_PER_LIST)]
        #[Assert\All([new Assert\Type('string'), new Assert\Regex('/' . Uuid::VALID_PATTERN . '/D')])]
        #[Assert\Unique]
        public array $layoutIds,
    ) {
    }
}
