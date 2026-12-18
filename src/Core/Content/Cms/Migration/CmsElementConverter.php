<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration;

use Shopware\Core\Content\Cms\CmsException;
use Shopware\Core\Content\Cms\DataResolver\CmsConfigPath;
use Shopware\Core\Content\Cms\Migration\Mapping\AbstractCmsMigrationMappingNode;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationElementMappingNode;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingRegistry;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Registry\AbstractContentSystemLayoutPresetRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\PropertySpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\StoredSchemaResolver;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceReference;
use Shopware\Core\Framework\ContentSystem\Mapping\StoredMappingInspector;
use Shopware\Core\Framework\Log\Package;

/**
 * Turns the nodes of a migration mapping into content-system element nodes, filling each property from the old
 * slot config its expression names. A static value is copied, a mapped one becomes a data mapping, and a
 * translatable property collects the value of every language into a language map.
 *
 * @internal
 */
#[Package('discovery')]
class CmsElementConverter
{
    public function __construct(
        private readonly CmsMigrationMappingRegistry $mappings,
        private readonly AbstractContentSystemLayoutPresetRegistry $presets,
        private readonly AbstractContentSystemElementTypeRegistry $types,
        private readonly StoredMappingInspector $mappingInspector,
        private readonly StoredSchemaResolver $storedSchema,
    ) {
    }

    /**
     * @return list<CmsMigrationNode>
     */
    public function convertSlot(CmsSlotSource $source, string $rootSource): array
    {
        $nodes = $this->mappings->get($source->type);
        if ($nodes === null) {
            throw CmsException::migrationElementNotMapped($source->type);
        }

        return $this->convertNodes($nodes, new CmsConversionScope($source, $rootSource), 'layout');
    }

    /**
     * @param list<AbstractCmsMigrationMappingNode> $nodes
     *
     * @return list<CmsMigrationNode>
     */
    private function convertNodes(array $nodes, CmsConversionScope $scope, string $path): array
    {
        $converted = [];
        foreach ($nodes as $index => $node) {
            if ($node->isPreset()) {
                array_push($converted, ...$this->presetNodes($node->getName(), $scope));

                continue;
            }

            $converted[] = $this->convertNode($node, $scope, $path . '.' . $index);
        }

        return $converted;
    }

    /**
     * The elements of a layout preset, as the preset system compiled them, with fresh ids so a preset used twice
     * in one page keeps its element ids unique.
     *
     * @return list<CmsMigrationNode>
     */
    private function presetNodes(string $presetId, CmsConversionScope $scope): array
    {
        if (!$this->presets->has($presetId)) {
            throw CmsException::migrationElementNotMapped($scope->source->type);
        }

        return array_map(CmsMigrationNode::fromPreset(...), $this->presets->get($presetId)->payload);
    }

    private function convertNode(CmsMigrationElementMappingNode $node, CmsConversionScope $scope, string $path): CmsMigrationNode
    {
        $component = $node->getName();
        if (!$this->types->has($component)) {
            throw CmsException::migrationElementNotMapped($scope->source->type);
        }

        $type = $this->types->get($component);
        $declared = $type->properties();
        $this->assertStorableKeys($node, $type, $scope, $path);
        $properties = [];
        $consumers = [];
        foreach ($node->acceptsContext as $consumerKey => $consumer) {
            $consumers[(string) $consumerKey] = $consumer;
        }

        foreach ($node->properties as $key => $value) {
            $key = (string) $key;
            $property = $declared[$key] ?? null;

            if (\is_array($value) && \array_key_exists('block', $value)) {
                $value = $this->transform($value, $scope->source->sectionPosition);
                if (!$this->isEmpty($value)) {
                    $properties[$key] = $property?->type()->inStoredShape($value) ?? $value;
                }

                continue;
            }

            if (!\is_array($value) || !\array_key_exists('config', $value)) {
                $properties[$key] = $property?->type()->inStoredShape($value) ?? $value;

                continue;
            }

            $this->assertMapTo($value, $type, $scope, $path . '.properties.' . $key);
            $this->assignExpression($component, $key, $property, $value, $scope, $properties, $consumers);
        }

        $slots = [];
        foreach ($node->slots as $name => $children) {
            $slots[(string) $name] = $this->convertNodes($children, $scope, $path . '.slots.' . $name);
        }

        return new CmsMigrationNode($component, $properties, $slots, $node->style, $consumers);
    }

    /**
     * Only the element type knows its properties, so a misspelled property of a mapping fails here with its position
     * instead of storing the value under a key nothing reads. A key is a declared property or a key the type stores a
     * value under, such as `mediaId` for the image's `media`.
     */
    private function assertStorableKeys(CmsMigrationElementMappingNode $node, ContentSystemElementTypeSpecification $type, CmsConversionScope $scope, string $path): void
    {
        $storable = [...$type->properties(), ...$this->storedSchema->resolve($type)];
        foreach (array_keys($node->properties) as $key) {
            if (!\array_key_exists((string) $key, $storable)) {
                throw CmsException::migrationInvalidMapping(
                    \sprintf('mapping of the CMS element "%s"', $scope->source->type),
                    $path . '.properties.' . $key,
                    \sprintf('"%s" has no property "%s", allowed are: %s', $type->name(), $key, implode(', ', array_keys($storable))),
                );
            }
        }
    }

    /**
     * A mapped value is assigned to the property `mapTo` names, so a misspelled one fails here with its position
     * instead of dropping every mapped value.
     *
     * @param array<string, mixed> $expression
     */
    private function assertMapTo(array $expression, ContentSystemElementTypeSpecification $type, CmsConversionScope $scope, string $path): void
    {
        if (!\is_string($expression['mapTo'] ?? null)) {
            return;
        }

        $mappable = [];
        foreach ($type->properties() as $name => $property) {
            if ($property->mappable() || $property->inlineMappable()) {
                $mappable[] = (string) $name;
            }
        }

        if (!\in_array($expression['mapTo'], $mappable, true)) {
            throw CmsException::migrationInvalidMapping(
                \sprintf('mapping of the CMS element "%s"', $scope->source->type),
                $path . '.mapTo',
                \sprintf('"%s" has no mappable property "%s", mappable are: %s', $type->name(), $expression['mapTo'], implode(', ', $mappable)),
            );
        }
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
        CmsConversionScope $scope,
        array &$properties,
        array &$consumers,
    ): void {
        $source = $scope->source;
        $translatable = $property?->type()->translatable() ?? false;
        $values = [];

        foreach ($translatable ? array_keys($source->configs) : [Defaults::LANGUAGE_SYSTEM] as $languageId) {
            $path = new CmsConfigPath($expression['config']);
            $entry = $source->configs[$languageId][$path->field] ?? null;
            $origin = \is_array($entry) ? (string) ($entry['source'] ?? 'static') : 'static';
            $value = \is_array($entry) ? ($entry['value'] ?? null) : null;

            if ($origin === 'static') {
                $value = $this->transform($expression, $this->readPath($path, $value));
                // A text the author emptied stays empty; only a value that was never set leaves room for a filler.
                if (!$this->isEmpty($value) || ($translatable && $value === '')) {
                    $values[$languageId] = $value;
                }

                continue;
            }

            if ($origin !== 'mapped' || !\is_string($value) || $value === '') {
                continue;
            }

            $destination = \is_string($expression['mapTo'] ?? null) ? $expression['mapTo'] : $key;
            $mapped = $this->mapValue($component, $destination, $value, $scope);
            if (\is_string($mapped)) {
                $values[$languageId] = str_replace('%s', $mapped, $expression['mappedFormat'] ?? '%s');
            } elseif (\is_array($mapped) && ($languageId === Defaults::LANGUAGE_SYSTEM || !isset($consumers[$destination]))) {
                // A whole-field mapping is one for all languages, the system language's when it has one.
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
    private function mapValue(string $component, string $destination, string $oldPath, CmsConversionScope $scope): string|array|null
    {
        $path = preg_replace('/^landingPage(?=\.|$)/D', 'landing_page', $oldPath) ?? $oldPath;

        if ($this->mappingInspector->isInlineMappable($component, $destination)) {
            if ($this->mappingInspector->admitInlinePath($path, $scope->rootSource) instanceof ContentSystemException) {
                return null;
            }

            return '{{map:' . $path . '}}';
        }

        $segments = explode('.', $path, 2);
        $candidate = $this->mappingInspector->admitProperty($component, $destination, MappingSourceReference::root($segments[0], $segments[1] ?? null), $scope->rootSource);
        if ($candidate instanceof ContentSystemException) {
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
        if (isset($expression['map']) && \is_scalar($value)) {
            // YAML only takes a `true` or `false` map key quoted, so a boolean is looked up by that string.
            $mapKey = \is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            if (\array_key_exists($mapKey, $expression['map'])) {
                $value = $expression['map'][$mapKey];
            }
        }

        return $this->isEmpty($value) ? ($expression['default'] ?? $value) : $value;
    }

    /**
     * A path with `*` yields the list of found values without empty ones, any other path the one value, as the
     * media usage index reads them ({@see \Shopware\Core\Content\Media\Cms\CmsElementMediaIdsProvider}).
     */
    private function readPath(CmsConfigPath $path, mixed $value): mixed
    {
        $values = $path->read($value);
        if (!$path->hasWildcard()) {
            return $values[0] ?? null;
        }

        return array_values(array_filter($values, fn (mixed $found): bool => !$this->isEmpty($found)));
    }

    private function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }
}
