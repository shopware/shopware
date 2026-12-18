<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Type\Specification;

use Shopware\Core\Framework\ContentSystem\ContentSystemException;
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
     * @param string $description English description the Administration shows when no translation exists, empty when not declared
     * @param string|null $title English title the Administration shows instead of the slot name
     * @param string|null $titleSnippet Administration snippet key that translates the title
     * @param string|null $descriptionSnippet Administration snippet key that translates the description
     * @param list<SlotContentNode> $defaultContent
     */
    public function __construct(
        private string $name,
        private ?int $maxElements,
        private array $allowList,
        private string $description,
        private ?string $title = null,
        private ?string $titleSnippet = null,
        private ?string $descriptionSnippet = null,
        private ?SlotRepeatSpecification $repeat = null,
        private array $defaultContent = [],
    ) {
        $this->rejectMalformedDefaultContent($defaultContent);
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
     * The elements a freshly scaffolded element of the declaring type receives in this slot while the slot holds none.
     * It stays a server-side detail of the declaration, so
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
            $this->title,
            $this->titleSnippet,
            $this->descriptionSnippet,
            $this->repeat,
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

    /**
     * The YAML and app declarations build the nodes from a list `SlotDefaultContent` checked, so this guard serves a
     * type loader that builds the specification itself.
     *
     * @param array<array-key, mixed> $defaultContent
     */
    private function rejectMalformedDefaultContent(array $defaultContent): void
    {
        if (!array_is_list($defaultContent)) {
            throw ContentSystemException::invalidMapValue('Slot default content', $this->name, 'list', 'array');
        }

        foreach ($defaultContent as $node) {
            if (!$node instanceof SlotContentNode) {
                throw ContentSystemException::invalidMapValue('Slot default content', $this->name, SlotContentNode::class, get_debug_type($node));
            }
        }
    }
}
