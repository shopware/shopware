<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto;

use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Validation\SlotDefaultContent;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @internal
 *
 * @phpstan-import-type SlotContentNode from SlotSpecification
 */
#[Package('framework')]
#[SlotDefaultContent]
final readonly class SlotSpecificationDto
{
    /**
     * @param list<string> $allowList
     * @param array<array-key, mixed> $defaultContent the raw declaration, which {@see SlotDefaultContent} checks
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
        public array $defaultContent = [],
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
        // INVARIANT: the type load rejects a declaration that violates SlotDefaultContent, so only well-formed nodes arrive here.
        /** @var list<SlotContentNode> $defaultContent */
        $defaultContent = $this->defaultContent;

        return new SlotSpecification(
            $this->name,
            $this->maxElements,
            $this->allowList,
            $this->description,
            $this->repeat?->toSlotRepeatSpecification(),
            $defaultContent,
            $this->title,
            $this->titleSnippet,
            $this->descriptionSnippet,
        );
    }
}
