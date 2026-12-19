<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Api;

use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewQuery;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Body of the assign action: the layouts that get a label, at most {@see LayoutOverviewQuery::MAX_IDS_PER_LIST}. The
 * label is either `labelId`, a label that exists, or `label`, the name and the colour of a label that the action creates
 * when no label has the name. Exactly one of the two is set.
 *
 * @internal
 */
#[Package('framework')]
final readonly class ContentLayoutLabelAssignRequest
{
    /**
     * @param list<string> $layoutIds
     */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Count(max: LayoutOverviewQuery::MAX_IDS_PER_LIST)]
        #[Assert\All([new Assert\Type('string'), new Assert\Regex('/' . Uuid::VALID_PATTERN . '/D')])]
        #[Assert\Unique]
        public array $layoutIds,
        #[Assert\Regex('/' . Uuid::VALID_PATTERN . '/D')]
        public ?string $labelId = null,
        #[Assert\Valid]
        public ?ContentLayoutLabelRequest $label = null,
    ) {
    }

    #[Assert\Callback]
    public function validateOneLabel(ExecutionContextInterface $context): void
    {
        if (($this->labelId === null) === ($this->label === null)) {
            $context->buildViolation('Exactly one of "labelId" and "label" must be set.')->atPath('labelId')->addViolation();
        }
    }
}
