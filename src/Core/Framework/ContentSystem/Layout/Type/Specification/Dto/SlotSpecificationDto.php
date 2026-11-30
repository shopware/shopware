<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto;

use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @internal
 */
#[Package('framework')]
final readonly class SlotSpecificationDto
{
    /**
     * @param list<string> $allowList
     */
    public function __construct(
        #[Assert\NotBlank]
        public string $name,
        #[Assert\Positive]
        public ?int $maxElements,
        public array $allowList,
        public string $description,
        #[Assert\Valid]
        public ?SlotRepeatSpecificationDto $repeat = null,
        #[Assert\NotBlank(allowNull: true)]
        public ?string $title = null,
        #[Assert\NotBlank(allowNull: true)]
        public ?string $titleSnippet = null,
        #[Assert\NotBlank(allowNull: true)]
        public ?string $descriptionSnippet = null,
    ) {
    }

    public function toSlotSpecification(): SlotSpecification
    {
        return new SlotSpecification(
            $this->name,
            $this->maxElements,
            $this->allowList,
            $this->description,
            $this->repeat?->toSlotRepeatSpecification(),
            $this->title,
            $this->titleSnippet,
            $this->descriptionSnippet,
        );
    }
}
