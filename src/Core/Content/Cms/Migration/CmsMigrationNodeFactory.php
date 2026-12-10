<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration;

use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Builds the encoded element nodes the migration attaches to a layout, the placeholder among them.
 *
 * @internal
 *
 * @phpstan-type Node array<string, mixed>
 */
#[Package('discovery')]
class CmsMigrationNodeFactory
{
    public const CONTAINER = 'Sw:Grid:Container';

    public const PLACEHOLDER_COMPONENT = 'Sw:Content:Text';

    /**
     * @param array<string, mixed> $properties
     * @param array<string, list<Node>> $slots
     * @param array<string, mixed> $style
     * @param array<string, mixed> $consumers
     *
     * @return Node
     */
    public function node(string $component, array $properties = [], array $slots = [], array $style = [], array $consumers = []): array
    {
        return array_filter([
            'id' => Uuid::randomHex(),
            'component' => $component,
            'properties' => $properties,
            'slots' => $slots,
            'style' => $style,
            'acceptsContext' => $consumers,
        ], static fn (mixed $value): bool => $value !== []);
    }

    /**
     * @param Node $node
     *
     * @return Node
     */
    public function withFreshIds(array $node): array
    {
        $node['id'] = Uuid::randomHex();
        foreach ($node['slots'] ?? [] as $slot => $children) {
            $node['slots'][$slot] = array_map($this->withFreshIds(...), $children);
        }

        return $node;
    }

    /**
     * @return Node
     */
    public function placeholder(string $type, ?string $slotName = null): array
    {
        $text = \sprintf(
            '<p>Migration placeholder: the CMS element "%s"%s has no Experience Studio equivalent yet.</p>',
            htmlspecialchars($type, \ENT_QUOTES),
            $slotName === null ? '' : \sprintf(' (slot "%s")', htmlspecialchars($slotName, \ENT_QUOTES)),
        );

        return $this->node(self::PLACEHOLDER_COMPONENT, ['text' => [Defaults::LANGUAGE_SYSTEM => $text]]);
    }
}
