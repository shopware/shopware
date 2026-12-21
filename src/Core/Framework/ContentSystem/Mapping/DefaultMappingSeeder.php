<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Mapping;

use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerBaseKeyResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ContextConsumer;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ContextDefinitions;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\RepeatedSlotResolver;
use Shopware\Core\Framework\Log\Package;

/**
 * Seeds a property's declared default mapping on explicitly reported fresh scaffolds when the layout root source
 * offers it. An existing consumer always wins, so an explicit author mapping is preserved. With no matching root
 * source, the property remains unmapped. Ordinary saves and duplicate clones do not receive default mappings.
 *
 * Inside a repeated slot the item source of the slot is asked first: when its catalogue offers a compatible
 * candidate, the default is seeded as an item-scoped mapping and the root source is not consulted for it.
 *
 * @internal
 */
#[Package('framework')]
final readonly class DefaultMappingSeeder
{
    public function __construct(
        private AbstractContentSystemElementTypeRegistry $types,
        private StoredMappingInspector $mappingInspector,
        private RepeatedSlotResolver $repeatedSlots,
    ) {
    }

    /**
     * @param list<string> $elementIds freshly scaffolded elements in this mutation, excluding duplicate clones
     */
    public function seed(StoredTree $tree, array $elementIds): StoredTree
    {
        if ($elementIds === []) {
            return $tree;
        }

        $rootSource = $tree->rootSource === '' ? null : $tree->rootSource;
        $targets = array_fill_keys($elementIds, true);
        $itemSources = $this->repeatedSlots->itemSources($tree->roots);

        $roots = array_map(
            fn (StoredElement $element): StoredElement => $this->seedElement($element, $rootSource, $itemSources, $targets),
            $tree->roots
        );

        return $roots === $tree->roots ? $tree : $tree->withRoots($roots);
    }

    /**
     * @param array<string, string> $itemSources element id => item source of the enclosing repeated slot
     * @param array<string, true> $targets
     */
    private function seedElement(StoredElement $element, ?string $rootSource, array $itemSources, array $targets): StoredElement
    {
        $specification = isset($targets[$element->id]) && $this->types->has($element->component)
            ? $this->types->get($element->component)
            : null;
        $consumers = $element->contextDefinitions->getAllConsumers();
        $baseKeyResolver = new ConsumerBaseKeyResolver();
        $occupiedBaseKeys = [];
        foreach ($consumers as $contextKey => $consumer) {
            $occupiedBaseKeys[$baseKeyResolver->resolve($consumer->propertyAlias ?? (string) $contextKey)] = true;
        }
        $changed = false;

        foreach ($specification?->properties() ?? [] as $propertyKey => $property) {
            $source = $property->defaultMapping();
            $baseKey = $baseKeyResolver->resolve($propertyKey);
            if (!$property->mappable() || $source === null || isset($consumers[$propertyKey]) || isset($occupiedBaseKeys[$baseKey])) {
                continue;
            }

            $consumer = $this->defaultConsumer($element->component, $propertyKey, $source, $itemSources[$element->id] ?? null, ConsumerScope::Item)
                ?? $this->defaultConsumer($element->component, $propertyKey, $source, $rootSource, ConsumerScope::Root);
            if ($consumer === null) {
                continue;
            }

            $consumers[$propertyKey] = $consumer;
            $occupiedBaseKeys[$baseKey] = true;
            $changed = true;
        }

        $slots = [];
        foreach ($element->slots as $slot => $children) {
            $slots[$slot] = array_map(
                fn (StoredElement $child): StoredElement => $this->seedElement($child, $rootSource, $itemSources, $targets),
                $children
            );
        }

        if (!$changed && $slots === $element->slots) {
            return $element;
        }

        $definitions = $changed
            ? new ContextDefinitions($element->contextDefinitions->getAllProviders(), $consumers)
            : $element->contextDefinitions;

        return $element->withContextDefinitions($definitions)->withSlots($slots);
    }

    /**
     * @param string|null $catalogueSource the source whose catalogue must offer the default, null when there is none
     */
    private function defaultConsumer(
        string $component,
        string $propertyKey,
        MappingSourceReference $source,
        ?string $catalogueSource,
        ConsumerScope $scope,
    ): ?ContextConsumer {
        if ($catalogueSource === null) {
            return null;
        }

        $candidate = $this->mappingInspector->admitProperty($component, $propertyKey, $source, $catalogueSource);
        if ($candidate instanceof ContentSystemException) {
            return null;
        }

        return new ContextConsumer(
            $candidate->contextType,
            false,
            scope: $scope,
            source: $candidate->source,
        );
    }
}
