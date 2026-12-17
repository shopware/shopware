<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type\Specification;

use Shopware\Core\Framework\Log\Package;

/**
 * @phpstan-type SlotSchema = array{
 *     name: string,
 *     maxElements: int|null,
 *     allowList: list<string>,
 *     title?: string,
 *     titleSnippet?: string,
 *     descriptionSnippet?: string,
 *     description: string
 * }
 */
#[Package('framework')]
final readonly class SlotSpecification
{
    /**
     * @param list<string> $allowList
     * @param string $description English description the Administration shows when no translation exists, empty when not declared
     * @param string|null $title English title the Administration shows instead of the slot name
     * @param string|null $titleSnippet Administration snippet key that translates the title
     * @param string|null $descriptionSnippet Administration snippet key that translates the description
     */
    public function __construct(
        private string $name,
        private ?int $maxElements,
        private array $allowList,
        private string $description,
        private ?string $title = null,
        private ?string $titleSnippet = null,
        private ?string $descriptionSnippet = null,
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * @return SlotSchema
     */
    public function toSchema(): array
    {
        return [
            'name' => $this->name,
            'maxElements' => $this->maxElements,
            'allowList' => $this->allowList,
            ...($this->title !== null ? ['title' => $this->title] : []),
            ...($this->titleSnippet !== null ? ['titleSnippet' => $this->titleSnippet] : []),
            ...($this->descriptionSnippet !== null ? ['descriptionSnippet' => $this->descriptionSnippet] : []),
            'description' => $this->description,
        ];
    }
}
