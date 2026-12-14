<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto;

use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotContentNode;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Validation\SlotDefaultContent;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @internal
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
        return new SlotSpecification(
            $this->name,
            $this->maxElements,
            $this->allowList,
            $this->description,
            $this->title,
            $this->titleSnippet,
            $this->descriptionSnippet,
            $this->repeat?->toSlotRepeatSpecification(),
            array_values(array_map(self::toContentNode(...), $this->defaultContent)),
        );
    }

    /**
     * @param array<array-key, mixed> $node a node {@see SlotDefaultContent} accepted
     */
    private static function toContentNode(array $node): SlotContentNode
    {
        $slots = [];
        foreach ($node['slots'] ?? [] as $name => $children) {
            $slots[(string) $name] = array_values(array_map(self::toContentNode(...), $children));
        }

        return new SlotContentNode($node['component'], $node['properties'] ?? [], $slots);
    }
}
