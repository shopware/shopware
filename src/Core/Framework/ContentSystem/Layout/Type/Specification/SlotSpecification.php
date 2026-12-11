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
 * @phpstan-type SlotContentNode = array{component: string, properties?: array<string, mixed>, slots?: array<string, list<array<string, mixed>>>}
 */
#[Package('framework')]
final readonly class SlotSpecification
{
    /**
     * @param list<string> $allowList
     * @param list<SlotContentNode> $defaultContent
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
        private array $defaultContent = [],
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
     * Null for a slot without a cap on its child count.
     */
    public function maxElements(): ?int
    {
        return $this->maxElements;
    }

    /**
     * @return list<string> the component types the slot admits, every type when empty
     */
    public function allowList(): array
    {
        return $this->allowList;
    }

    /**
     * Null for a slot the template renders once.
     */
    public function repeat(): ?SlotRepeatSpecification
    {
        return $this->repeat;
    }

    /**
     * The elements a freshly scaffolded element of the declaring type receives in this slot while the slot holds none,
     * in the shape a preset's `layout` nodes take. It stays a server-side detail of the declaration, so
     * {@see self::toSchema()} leaves it out.
     *
     * @return list<SlotContentNode>
     */
    public function defaultContent(): array
    {
        return $this->defaultContent;
    }

    public function withoutDefaultContent(): self
    {
        return new self(
            $this->name,
            $this->maxElements,
            $this->allowList,
            $this->description,
            $this->repeat,
            title: $this->title,
            titleSnippet: $this->titleSnippet,
            descriptionSnippet: $this->descriptionSnippet,
        );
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
