<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto;

use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotRepeatSpecification;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @internal
 */
#[Package('framework')]
final readonly class SlotRepeatSpecificationDto
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Regex(pattern: '/\./', message: 'must name a top-level property, not a dot path', match: false)]
        public string $over,
        #[Assert\NotBlank]
        #[Assert\Regex(pattern: '/\./', message: 'must be a name without dots', match: false)]
        public string $as,
    ) {
    }

    public function toSlotRepeatSpecification(): SlotRepeatSpecification
    {
        return new SlotRepeatSpecification($this->over, $this->as);
    }
}
