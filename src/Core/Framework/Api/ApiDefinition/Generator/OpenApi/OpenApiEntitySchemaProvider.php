<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi;

use Shopware\Core\Framework\Api\ApiDefinition\DefinitionService;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\BundleSchemaPathCollection;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApiFileLoader;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApiNullableConverter;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\StoreApiGenerator;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelDefinitionInstanceRegistry;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * @internal
 *
 * Builds the OpenAPI component schema of one entity, as the Admin API or the Store API document holds it,
 * without generating the whole document. The definition schema builder works per entity already, so a read
 * costs one entity plus the hand-written schema files that overlay it (Product, Category, ...). Parsing those
 * files takes a few hundred milliseconds for the Store API, so the parsed schemas are cached. They only change
 * with a deployment or a plugin lifecycle change, both of which clear the cache.
 *
 * The Store API document holds an entity only when a hand-written schema owns it or its paths reference it,
 * so the Store API side serves only those entities. Their names are cached the same way.
 *
 * @phpstan-import-type Api from DefinitionService
 */
#[Package('framework')]
class OpenApiEntitySchemaProvider
{
    final public const OVERLAY_CACHE_KEY_PREFIX = 'core_framework_api_openapi_overlays_';

    final public const STORE_API_SCHEMA_NAMES_CACHE_KEY = 'core_framework_api_openapi_store_api_schema_names';

    /**
     * @var array<string, array<string, array<string, mixed>>>
     */
    private array $overlays = [];

    /**
     * @var array<string, int>|null
     */
    private ?array $storeApiSchemaNames = null;

    /**
     * @param array{Framework: array{path: string}} $bundles
     */
    public function __construct(
        private readonly DefinitionInstanceRegistry $definitionRegistry,
        private readonly SalesChannelDefinitionInstanceRegistry $salesChannelDefinitionRegistry,
        private readonly OpenApiDefinitionSchemaBuilder $schemaBuilder,
        private readonly BundleSchemaPathCollection $bundleSchemaPathCollection,
        private readonly array $bundles,
        private readonly CacheInterface $cache,
        private readonly StoreApiGenerator $storeApiGenerator,
    ) {
    }

    /**
     * The entities that have a schema in the given API, sorted by name.
     *
     * @param Api $api
     *
     * @return list<string>
     */
    public function getEntityNames(string $api): array
    {
        $forSalesChannel = $api === DefinitionService::STORE_API;
        $registry = $forSalesChannel ? $this->salesChannelDefinitionRegistry : $this->definitionRegistry;

        $names = [];
        foreach ($registry->getDefinitions() as $definition) {
            if ($this->isDocumented($definition, $forSalesChannel)) {
                $names[] = $definition->getEntityName();
            }
        }

        sort($names);

        return $names;
    }

    /**
     * Returns the component schema of an entity, keyed by its schema name (for example `Category`),
     * or null when the API has no schema for it.
     *
     * @param Api $api
     *
     * @return array<string, array<string, mixed>>|null
     */
    public function getSchema(string $api, string $entityName): ?array
    {
        $forSalesChannel = $api === DefinitionService::STORE_API;
        $registry = $forSalesChannel ? $this->salesChannelDefinitionRegistry : $this->definitionRegistry;

        if (!$registry->has($entityName)) {
            return null;
        }

        $definition = $registry->getByEntityName($entityName);
        if (!$this->isDocumented($definition, $forSalesChannel)) {
            return null;
        }

        $schemaName = $this->schemaBuilder->getSchemaName($definition);
        $overlay = $this->getOverlays($api)[$schemaName] ?? null;

        if ($forSalesChannel && $overlay !== null) {
            // A hand-written Store API schema owns the entity. The definition only adds the extensions.
            $generated = $this->schemaBuilder->getExtensionSchemaByDefinition($definition, $this->getResourceUri($definition), true);
        } else {
            $generated = $this->schemaBuilder->getSchemaByDefinition($definition, $this->getResourceUri($definition), $forSalesChannel, true);
        }

        $schema = [];
        if (isset($generated[$schemaName])) {
            $schema = json_decode($generated[$schemaName]->toJson(), true, 512, \JSON_THROW_ON_ERROR);
            unset($schema['schema']);
        }

        if ($overlay !== null) {
            $schema = (new OpenApiNullableConverter())->convertSchema(array_replace_recursive($schema, $overlay));
        }

        if ($schema === []) {
            return null;
        }

        if ($forSalesChannel) {
            $this->filterUndefinedRequiredProperties($schema);
        }

        return [$schemaName => $schema];
    }

    private function isDocumented(EntityDefinition $definition, bool $forSalesChannel): bool
    {
        $name = $definition->getEntityName();

        if (str_ends_with($name, '_translation') || str_starts_with($name, 'version')) {
            return false;
        }

        if (!$this->schemaBuilder->hasApiFields($definition, $forSalesChannel)) {
            return false;
        }

        // Every entity exposes `id`, `createdAt` and `updatedAt` to the Store API, but its document holds only the
        // entities a hand-written schema owns or a path references.
        return !$forSalesChannel || isset($this->getStoreApiSchemaNames()[$this->schemaBuilder->getSchemaName($definition)]);
    }

    /**
     * @return array<string, int> the schema names as keys
     */
    private function getStoreApiSchemaNames(): array
    {
        return $this->storeApiSchemaNames ??= $this->cache->get(
            self::STORE_API_SCHEMA_NAMES_CACHE_KEY,
            fn (): array => array_flip($this->storeApiGenerator->getDocumentedEntitySchemaNames($this->salesChannelDefinitionRegistry->getDefinitions())),
        );
    }

    private function getResourceUri(EntityDefinition $definition): string
    {
        return '/' . str_replace('_', '-', $definition->getEntityName());
    }

    /**
     * The hand-written component schemas of the API, which the generators overlay on the generated ones.
     *
     * @param Api $api
     *
     * @return array<string, array<string, mixed>>
     */
    private function getOverlays(string $api): array
    {
        if (isset($this->overlays[$api])) {
            return $this->overlays[$api];
        }

        return $this->overlays[$api] = $this->cache->get(self::OVERLAY_CACHE_KEY_PREFIX . $api, fn (): array => $this->loadOverlays($api));
    }

    /**
     * @param Api $api
     *
     * @return array<string, array<string, mixed>>
     */
    private function loadOverlays(string $api): array
    {
        $folder = $api === DefinitionService::STORE_API ? 'StoreApi' : 'AdminApi';
        // The core keeps its component schemas below `components`; the schema directories of a bundle or plugin, like
        // `Resources/Schema/AdminApi`, hold files of any shape, so they are read whole, as the generators read them.
        $schemaPaths = [];
        $corePath = $this->bundles['Framework']['path'] . '/Api/ApiDefinition/Generator/Schema/' . $folder . '/components/schemas';
        if (is_dir($corePath)) {
            $schemaPaths[] = $corePath;
        }

        $schemaPaths = array_merge($schemaPaths, $this->bundleSchemaPathCollection->getSchemaPaths($api, null));

        $spec = (new OpenApiFileLoader($schemaPaths))->loadOpenapiSpecification();
        $schemas = $spec['components']['schemas'] ?? [];

        /** @var array<string, array<string, mixed>> $schemas */
        return \is_array($schemas) ? $schemas : [];
    }

    /**
     * Same clean-up the Store API generator applies: a required list names no property the schema lacks.
     *
     * @param array<string, mixed> $schema
     */
    private function filterUndefinedRequiredProperties(array &$schema): void
    {
        foreach ($schema as &$value) {
            if (\is_array($value)) {
                $this->filterUndefinedRequiredProperties($value);
            }
        }
        unset($value);

        if (!isset($schema['required'], $schema['properties']) || !\is_array($schema['required']) || !\is_array($schema['properties'])) {
            return;
        }

        $properties = $schema['properties'];
        $schema['required'] = array_values(array_filter(
            $schema['required'],
            static fn (mixed $property): bool => \is_string($property) && isset($properties[$property])
        ));

        if ($schema['required'] === []) {
            unset($schema['required']);
        }
    }
}
