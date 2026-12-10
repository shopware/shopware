<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration;

use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingKind;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingRegistry;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Registry\AbstractContentSystemLayoutPresetRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\PropertySpecification;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceReference;
use Shopware\Core\Framework\ContentSystem\Mapping\StoredMappingInspector;
use Shopware\Core\Framework\Log\Package;

/**
 * Turns the nodes of a migration mapping into content-system element nodes, filling each property from the old
 * slot config its expression names. A static value is copied, a mapped one becomes a data mapping, and a
 * translatable property collects the value of every language into a language map.
 *
 * @internal
 *
 * @phpstan-import-type Node from CmsMigrationNodeFactory
 */
#[Package('discovery')]
class CmsElementConverter
{
    public function __construct(
        private readonly CmsMigrationMappingRegistry $mappings,
        private readonly AbstractContentSystemLayoutPresetRegistry $presets,
        private readonly CmsMigrationNodeFactory $nodes,
        private readonly AbstractContentSystemElementTypeRegistry $types,
        private readonly StoredMappingInspector $mappingInspector,
    ) {
    }

    /**
     * @return list<Node>
     */
    public function convertSlot(CmsSlotSource $source, string $rootSource, CmsMigrationNotes $notes): array
    {
        $mapping = $this->mappings->get(CmsMigrationMappingKind::Element, $source->type);
        if ($mapping === null) {
            $notes->add(\sprintf('Element "%s" (slot "%s") has no migration mapping and was replaced by a placeholder.', $source->type, $source->name));

            return [$this->nodes->placeholder($source->type, $source->name)];
        }

        $scope = new CmsConversionScope([$source->name => $source], $source->name, $rootSource, $notes, $source->sectionPosition);
        $nodes = $this->convertNodes($mapping['layout'], $scope);

        return $nodes;
    }

    /**
     * @param list<array<string, mixed>> $nodes validated mapping nodes
     *
     * @return list<Node>
     */
    public function convertNodes(array $nodes, CmsConversionScope $scope): array
    {
        $converted = [];
        foreach ($nodes as $node) {
            if (isset($node['slot'])) {
                $scope->markPlaced($node['slot']);
                if (isset($scope->sources[$node['slot']])) {
                    array_push($converted, ...$this->convertSlot($scope->sources[$node['slot']], $scope->rootSource, $scope->notes));
                }

                continue;
            }

            if (isset($node['preset'])) {
                array_push($converted, ...$this->presetNodes($node['preset'], $scope));

                continue;
            }

            $converted[] = $this->convertNode($node, $scope);
        }

        return $converted;
    }

    /**
     * The elements of a layout preset, as the preset system compiled them, with fresh ids so a preset used twice
     * in one page keeps its element ids unique.
     *
     * @return list<Node>
     */
    private function presetNodes(string $presetId, CmsConversionScope $scope): array
    {
        if (!$this->presets->has($presetId)) {
            $scope->notes->add(\sprintf('The mapping names the unknown preset "%s", a placeholder was used.', $presetId));

            return [$this->nodes->placeholder($presetId, $scope->ownSlot)];
        }

        return array_map($this->nodes->withFreshIds(...), $this->presets->get($presetId)->payload);
    }

    /**
     * @param array<string, mixed> $node
     *
     * @return Node
     */
    private function convertNode(array $node, CmsConversionScope $scope): array
    {
        $component = $node['component'];
        if (!$this->types->has($component)) {
            $origin = $scope->ownSlot === null ? 'block mapping' : \sprintf('mapping of element "%s"', $scope->sources[$scope->ownSlot]->type);
            $scope->notes->add(\sprintf('The %s names the unknown component "%s", a placeholder was used.', $origin, $component));

            return $this->nodes->placeholder($component, $scope->ownSlot);
        }

        $declared = $this->types->get($component)->properties();
        $properties = [];
        $consumers = [];
        foreach ((array) ($node['acceptsContext'] ?? []) as $consumerKey => $consumer) {
            $consumers[(string) $consumerKey] = $consumer;
        }

        foreach ($node['properties'] ?? [] as $key => $value) {
            $key = (string) $key;
            $property = $declared[$key] ?? null;

            if (\is_array($value) && \array_key_exists('block', $value)) {
                $value = $this->transform($value, $scope->sectionPosition);
                if (!$this->isEmpty($value)) {
                    $properties[$key] = $property?->type()->inStoredShape($value) ?? $value;
                }

                continue;
            }

            if (!\is_array($value) || !\array_key_exists('config', $value)) {
                $properties[$key] = $property?->type()->inStoredShape($value) ?? $value;

                continue;
            }

            $source = $scope->sources[$value['slot'] ?? $scope->ownSlot] ?? null;
            if ($source === null) {
                continue;
            }

            $scope->markRead($source->name);
            $this->assignExpression($component, $key, $property, $value, $source, $scope, $properties, $consumers);
        }

        $slots = [];
        foreach ($node['slots'] ?? [] as $name => $children) {
            $slots[(string) $name] = $this->convertNodes($children, $scope);
        }

        return $this->nodes->node($component, $properties, $slots, $node['style'] ?? [], $consumers);
    }

    /**
     * @param array<string, mixed> $expression
     * @param array<string, mixed> $properties
     * @param array<string, mixed> $consumers
     */
    private function assignExpression(
        string $component,
        string $key,
        ?PropertySpecification $property,
        array $expression,
        CmsSlotSource $source,
        CmsConversionScope $scope,
        array &$properties,
        array &$consumers,
    ): void {
        $translatable = $property?->type()->translatable() ?? false;
        $values = [];

        foreach ($translatable ? array_keys($source->configs) : [Defaults::LANGUAGE_SYSTEM] as $languageId) {
            $segments = explode('.', $expression['config']);
            $entry = $source->configs[$languageId][array_shift($segments)] ?? null;
            $origin = \is_array($entry) ? (string) ($entry['source'] ?? 'static') : 'static';
            $value = \is_array($entry) ? ($entry['value'] ?? null) : null;

            if ($origin === 'static') {
                $value = $this->transform($expression, $this->readPath($value, $segments));
                if (!$this->isEmpty($value)) {
                    $values[$languageId] = $value;
                }

                continue;
            }

            if ($origin !== 'mapped' || !\is_string($value) || $value === '') {
                $scope->notes->add(\sprintf('Element "%s": config "%s" uses the unsupported source "%s" and was dropped.', $source->type, $expression['config'], $origin));

                continue;
            }

            $destination = \is_string($expression['mapTo'] ?? null) ? $expression['mapTo'] : $key;
            $mapped = $this->mapValue($component, $destination, $value, $source, $scope);
            if (\is_string($mapped)) {
                $values[$languageId] = \sprintf($expression['mappedFormat'] ?? '%s', $mapped);
            } elseif (\is_array($mapped)) {
                $consumers[$destination] = $mapped;
            }
        }

        if ($values !== []) {
            $properties[$key] = $translatable ? $values : $values[Defaults::LANGUAGE_SYSTEM];
        }
    }

    /**
     * An old mapped value becomes an inline token when the destination takes inline mappings, and a whole-field
     * mapping consumer otherwise. The old CMS names the landing page root `landingPage`, the content system
     * `landing_page`.
     *
     * @return string|array<string, mixed>|null the token, the consumer, or null when the root source offers no such source
     */
    private function mapValue(string $component, string $destination, string $oldPath, CmsSlotSource $source, CmsConversionScope $scope): string|array|null
    {
        $path = preg_replace('/^landingPage(?=\.|$)/D', 'landing_page', $oldPath) ?? $oldPath;

        if ($this->mappingInspector->isInlineMappable($component, $destination)) {
            if ($this->mappingInspector->admitInlinePath($path, $scope->rootSource) instanceof ContentSystemException) {
                $scope->notes->add(\sprintf('Element "%s": the mapped value "%s" is not available for root source "%s" and was dropped.', $source->type, $oldPath, $scope->rootSource));

                return null;
            }

            return '{{map:' . $path . '}}';
        }

        $segments = explode('.', $path, 2);
        $candidate = $this->mappingInspector->admitProperty($component, $destination, MappingSourceReference::root($segments[0], $segments[1] ?? null), $scope->rootSource);
        if ($candidate instanceof ContentSystemException) {
            $scope->notes->add(\sprintf('Element "%s": the mapped value "%s" cannot be mapped to "%s.%s" (%s) and was dropped.', $source->type, $oldPath, $component, $destination, $candidate->getMessage()));

            return null;
        }

        return [
            'type' => $candidate->contextType->value,
            'required' => false,
            'scope' => ConsumerScope::Root->value,
            'source' => $candidate->source->jsonSerialize(),
        ];
    }

    /**
     * Applies `map`, then `default` to a static value.
     *
     * @param array<string, mixed> $expression
     */
    private function transform(array $expression, mixed $value): mixed
    {
        if (isset($expression['map']) && \is_scalar($value) && \array_key_exists((string) $value, $expression['map'])) {
            $value = $expression['map'][(string) $value];
        }

        return $this->isEmpty($value) ? ($expression['default'] ?? null) : $value;
    }

    /**
     * Follows the path segments after the config key into a static value, with the syntax the media usage index
     * reads slot config with ({@see \Shopware\Core\Content\Media\Cms\CmsElementMediaIdsProvider}): a segment
     * names a key, `*` stands for every entry of a list. A path with `*` yields the list of found values without
     * empty ones, any other path the one value.
     *
     * @param list<string> $segments
     */
    private function readPath(mixed $value, array $segments): mixed
    {
        if ($segments === []) {
            return $value;
        }

        $values = [$value];
        foreach ($segments as $segment) {
            $next = [];
            foreach ($values as $current) {
                if (!\is_array($current)) {
                    continue;
                }

                if ($segment === '*') {
                    array_push($next, ...array_values($current));
                } elseif (\array_key_exists($segment, $current)) {
                    $next[] = $current[$segment];
                }
            }
            $values = $next;
        }

        if (!\in_array('*', $segments, true)) {
            return $values[0] ?? null;
        }

        return array_values(array_filter($values, fn (mixed $found): bool => !$this->isEmpty($found)));
    }

    private function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }
}
