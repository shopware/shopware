<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewQuery;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of the assignment action of a template: the products or categories that get the template for all sales channels,
 * and those whose assignment to it for all sales channels ends. An id is in at most one of the two lists, and each list
 * has at most {@see LayoutOverviewQuery::MAX_IDS_PER_LIST} ids.
 *
 * @internal
 */
#[Package('framework')]
final readonly class ContentLayoutAssignmentRequest
{
    /**
     * @param list<string> $assign
     * @param list<string> $unassign
     */
    public function __construct(
        #[Assert\Count(max: LayoutOverviewQuery::MAX_IDS_PER_LIST)]
        #[Assert\All([new Assert\Type('string'), new Assert\Regex('/' . Uuid::VALID_PATTERN . '/D')])]
        #[Assert\Unique]
        public array $assign = [],
        #[Assert\Count(max: LayoutOverviewQuery::MAX_IDS_PER_LIST)]
        #[Assert\All([new Assert\Type('string'), new Assert\Regex('/' . Uuid::VALID_PATTERN . '/D')])]
        #[Assert\Unique]
        public array $unassign = [],
    ) {
    }

    #[Assert\Callback]
    public function validateDisjoint(ExecutionContextInterface $context): void
    {
        $assign = array_filter($this->assign, 'is_string');
        $unassign = array_filter($this->unassign, 'is_string');

        if (array_intersect($assign, $unassign) !== []) {
            $context->buildViolation('An id must not be in both "assign" and "unassign".')->atPath('unassign')->addViolation();
        }
    }
}
