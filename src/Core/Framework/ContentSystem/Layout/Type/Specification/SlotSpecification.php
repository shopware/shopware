<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type\Specification;

use Shopware\Core\Framework\Log\Package;

/**
 * @phpstan-import-type SlotRepeatSchema from SlotRepeatSpecification
 *
 * @phpstan-type SlotSchema = array{
 *     name: string,
 *     maxElements: int|null,
 *     allowList: list<string>,
 *     title?: string,
 *     titleSnippet?: string,
 *     descriptionSnippet?: string,
 *     description: string,
 *     repeat: SlotRepeatSchema|null
 * }
 */
#[Package('framework')]
final readonly class SlotSpecification
{
    /**
     * @param list<string> $allowList
     * @param string|null $title English title the Administration shows instead of the slot name
     * @param string|null $titleSnippet Administration snippet key that translates the title
     * @param string|null $descriptionSnippet Administration snippet key for a short user-facing description of the slot
     */
    public function __construct(
        private string $name,
        private ?int $maxElements,
        private array $allowList,
        private string $description,
        private ?SlotRepeatSpecification $repeat = null,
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
     * Null for a slot the template renders once.
     */
    public function repeat(): ?SlotRepeatSpecification
    {
        return $this->repeat;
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
            'repeat' => $this->repeat?->toSchema(),
        ];
    }
}
