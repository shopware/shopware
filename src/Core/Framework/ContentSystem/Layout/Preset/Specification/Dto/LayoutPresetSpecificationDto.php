<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Preset\Specification\Dto;

use Shopware\Core\Framework\ContentSystem\Layout\Preset\Validation\LayoutPresetNodes;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationList;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The raw authoring form of a preset, before its `layout` shorthand is compiled into the runtime payload.
 *
 * @internal
 *
 * @codeCoverageIgnore
 */
#[Package('framework')]
final readonly class LayoutPresetSpecificationDto
{
    /**
     * @param list<array<string, mixed>> $layout
     * @param mixed $rootAssociations null when the declaration omits the required key; any other value is judged by the list constraint
     */
    public function __construct(
        #[Assert\NotBlank]
        public string $name,
        #[Assert\NotBlank]
        public string $description,
        #[Assert\NotBlank]
        public string $icon,
        #[Assert\Type(type: 'list', message: 'The "layout" field must be a list of elements.')]
        #[LayoutPresetNodes]
        public array $layout,
        #[Assert\NotNull(message: 'The "rootAssociations" field must be declared.')]
        #[RootAssociationList]
        public mixed $rootAssociations,
        #[Assert\NotBlank(allowNull: true)]
        public ?string $category = null,
        public int $priority = 0,
        #[Assert\NotBlank(allowNull: true)]
        public ?string $illustration = null,
        #[Assert\NotBlank(allowNull: true)]
        public ?string $nameSnippet = null,
        #[Assert\NotBlank(allowNull: true)]
        public ?string $descriptionSnippet = null,
    ) {
    }
}
