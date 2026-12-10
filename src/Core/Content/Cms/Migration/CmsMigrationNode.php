<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * An element of a migrated layout, before it is attached to the layout.
 *
 * @internal
 */
#[Package('discovery')]
final readonly class CmsMigrationNode
{
    public const CONTAINER = 'Sw:Grid:Container';

    public string $id;

    /**
     * @param array<string, mixed> $properties
     * @param array<string, list<self>> $slots
     * @param array<string, mixed> $style
     * @param array<string, mixed> $acceptsContext
     */
    public function __construct(
        public string $component,
        public array $properties = [],
        public array $slots = [],
        public array $style = [],
        public array $acceptsContext = [],
        ?string $id = null,
    ) {
        $this->id = $id ?? Uuid::randomHex();
    }

    /**
     * A grid container holding the given children in its content slot.
     *
     * @param list<self> $children
     * @param array<string, mixed> $properties
     * @param array<string, mixed> $style
     */
    public static function container(array $children = [], array $properties = [], array $style = []): self
    {
        return new self(self::CONTAINER, $properties, ['content' => $children], $style);
    }

    /**
     * A node of a layout preset's payload, with its children, under new ids, so a preset used twice in one page
     * keeps the element ids unique.
     *
     * @param array<string, mixed> $element
     */
    public static function fromPreset(array $element): self
    {
        $slots = [];
        foreach ($element['slots'] ?? [] as $name => $children) {
            $slots[(string) $name] = array_values(array_map(self::fromPreset(...), $children));
        }

        return new self($element['component'], $element['properties'] ?? [], $slots, $element['style'] ?? [], $element['acceptsContext'] ?? []);
    }

    /**
     * The same node with the given parts replaced.
     *
     * @param array<string, mixed>|null $properties
     * @param array<string, list<self>>|null $slots
     * @param array<string, mixed>|null $style
     * @param array<string, mixed>|null $acceptsContext
     */
    public function with(?array $properties = null, ?array $slots = null, ?array $style = null, ?array $acceptsContext = null): self
    {
        return new self(
            $this->component,
            $properties ?? $this->properties,
            $slots ?? $this->slots,
            $style ?? $this->style,
            $acceptsContext ?? $this->acceptsContext,
            $this->id,
        );
    }

    /**
     * The children of all slots, in slot order.
     *
     * @return list<self>
     */
    public function children(): array
    {
        return array_merge(...array_values($this->slots));
    }

    /**
     * The element as the content system decodes it, without the parts that are empty.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'id' => $this->id,
            'component' => $this->component,
            'properties' => $this->properties,
            'slots' => array_map(static fn (array $children): array => array_map(static fn (self $child): array => $child->toArray(), $children), $this->slots),
            'style' => $this->style,
            'acceptsContext' => $this->acceptsContext,
        ], static fn (mixed $value): bool => $value !== []);
    }
}
