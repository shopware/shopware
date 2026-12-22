<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\OpenApi;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiDefinition\DefinitionService;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\BundleSchemaPathCollection;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiDefinitionSchemaBuilder;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiEntitySchemaProvider;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiSchemaBuilder;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\StoreApiGenerator;
use Shopware\Core\Framework\Bundle;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelDefinitionInstanceRegistry;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\_fixtures\SimpleDefinition;
use Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\OpenApi\_fixtures\SimpleExtendedDefinition;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(OpenApiEntitySchemaProvider::class)]
class OpenApiEntitySchemaProviderTest extends TestCase
{
    /**
     * Each directory below holds the hand-written schemas of one case, laid out like the Framework bundle.
     */
    private const OVERLAY_FIXTURES = __DIR__ . '/_fixtures/overlay/';

    private ArrayAdapter $cache;

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
    }

    public function testEntityNamesAreSortedAndSkipTranslationsVersionsAndEntitiesWithoutApiFields(): void
    {
        $provider = $this->createProvider([
            $this->namedDefinition('zebra_translation'),
            $this->definition(SimpleExtendedDefinition::class),
            $this->namedDefinition('version_commit'),
            $this->namedDefinition('hidden'),
            $this->definition(SimpleDefinition::class),
        ]);

        static::assertSame(['simple', 'simple_extended'], $provider->getEntityNames(DefinitionService::API));
        static::assertSame(['simple', 'simple_extended'], $provider->getEntityNames(DefinitionService::STORE_API));
    }

    public function testEntityNamesFollowTheRequestedApiRegistry(): void
    {
        $admin = $this->registry([$this->definition(SimpleDefinition::class)]);
        $store = $this->salesChannelRegistry([$this->definition(SimpleExtendedDefinition::class)]);

        $provider = $this->createProvider([], $admin, $store);

        static::assertSame(['simple'], $provider->getEntityNames(DefinitionService::API));
        static::assertSame(['simple_extended'], $provider->getEntityNames(DefinitionService::STORE_API));
    }

    public function testSchemaOfAnEntityIsKeyedByItsSchemaName(): void
    {
        $provider = $this->createProvider([$this->definition(SimpleDefinition::class)]);

        $schemas = $provider->getSchema(DefinitionService::API, 'simple');

        static::assertIsArray($schemas);
        static::assertSame(['Simple'], array_keys($schemas));
        static::assertArrayNotHasKey('schema', $schemas['Simple']);
        static::assertSame('string', $schemas['Simple']['properties']['stringField']['type']);
        static::assertTrue($schemas['Simple']['properties']['readOnlyField']['readOnly']);
    }

    public function testUnknownTranslationAndApiLessEntitiesHaveNoSchema(): void
    {
        $provider = $this->createProvider([
            $this->definition(SimpleDefinition::class),
            $this->namedDefinition('simple_translation'),
            $this->namedDefinition('hidden'),
        ]);

        static::assertNull($provider->getSchema(DefinitionService::API, 'not_an_entity'));
        static::assertNull($provider->getSchema(DefinitionService::API, 'simple_translation'));
        static::assertNull($provider->getSchema(DefinitionService::API, 'hidden'));
        static::assertNull($provider->getSchema(DefinitionService::STORE_API, 'hidden'));
    }

    public function testAdminOverlayIsMergedOverTheGeneratedSchema(): void
    {
        $provider = $this->createProvider([$this->definition(SimpleDefinition::class)], overlay: 'admin-description');

        $schema = $provider->getSchema(DefinitionService::API, 'simple')['Simple'] ?? null;

        static::assertIsArray($schema);
        static::assertSame('Hand-written description', $schema['description']);
        static::assertSame('Overlay field description', $schema['properties']['stringField']['description']);
        static::assertSame('string', $schema['properties']['stringField']['type']);
        static::assertSame('integer', $schema['properties']['intField']['type']);
    }

    /**
     * @param 'api'|'store-api' $api
     */
    #[DataProvider('apis')]
    public function testASchemaFileOfABundleIsMergedOverTheGeneratedSchema(string $api): void
    {
        // Bundles keep their component schemas in `Resources/Schema/{AdminApi,StoreApi}/*.json`, not below a `components/schemas` directory.
        $bundle = new class(self::OVERLAY_FIXTURES . '../overlay-bundle') extends Bundle {
            public function __construct(private readonly string $bundlePath)
            {
            }

            public function getPath(): string
            {
                return $this->bundlePath;
            }
        };
        $provider = $this->createProvider([$this->definition(SimpleDefinition::class)], bundles: [$bundle]);

        $schema = $provider->getSchema($api, 'simple')['Simple'] ?? null;

        static::assertIsArray($schema);
        static::assertSame('Bundle description', $schema['description']);
        static::assertSame('Bundle field description', $schema['properties']['stringField']['description']);
    }

    /**
     * @return iterable<string, array{'api'|'store-api'}>
     */
    public static function apis(): iterable
    {
        yield 'admin api' => [DefinitionService::API];
        yield 'store api' => [DefinitionService::STORE_API];
    }

    public function testOverlaysAreParsedOncePerApiAndCached(): void
    {
        $cacheKey = OpenApiEntitySchemaProvider::OVERLAY_CACHE_KEY_PREFIX . DefinitionService::API;
        $provider = $this->createProvider([$this->definition(SimpleDefinition::class)], overlay: 'admin-first');

        static::assertSame('first', $provider->getSchema(DefinitionService::API, 'simple')['Simple']['description'] ?? null);
        static::assertTrue($this->cache->hasItem($cacheKey));
        static::assertFalse($this->cache->hasItem(OpenApiEntitySchemaProvider::OVERLAY_CACHE_KEY_PREFIX . DefinitionService::STORE_API));

        // Another provider takes the cached overlays and does not read its own files.
        $other = $this->createProvider([$this->definition(SimpleDefinition::class)], overlay: 'admin-second');
        static::assertSame('first', $other->getSchema(DefinitionService::API, 'simple')['Simple']['description'] ?? null);

        // The provider keeps its parsed copy, so it neither reads the files nor fills the cache again.
        $this->cache->clear();
        static::assertSame('first', $provider->getSchema(DefinitionService::API, 'simple')['Simple']['description']);
        static::assertFalse($this->cache->hasItem($cacheKey));
    }

    public function testTheStoreApiOffersOnlyTheEntitiesItsDocumentReferences(): void
    {
        $provider = $this->createProvider(
            [$this->definition(SimpleDefinition::class), $this->definition(SimpleExtendedDefinition::class)],
            storeApiPaths: 'store-paths-simple-only',
        );

        static::assertSame(['simple'], $provider->getEntityNames(DefinitionService::STORE_API));
        static::assertNull($provider->getSchema(DefinitionService::STORE_API, 'simple_extended'));
        static::assertNotNull($provider->getSchema(DefinitionService::STORE_API, 'simple'));
        static::assertSame(['simple', 'simple_extended'], $provider->getEntityNames(DefinitionService::API));
        static::assertNotNull($provider->getSchema(DefinitionService::API, 'simple_extended'));
    }

    public function testTheStoreApiOffersAnEntityAHandWrittenSchemaOwnsWithoutAPath(): void
    {
        $provider = $this->createProvider([$this->definition(SimpleDefinition::class)], overlay: 'store-owned', storeApiPaths: 'store-owned');

        static::assertSame(['simple'], $provider->getEntityNames(DefinitionService::STORE_API));
    }

    public function testTheStoreApiEntityNamesAreResolvedOnceAndCached(): void
    {
        $provider = $this->createProvider([$this->definition(SimpleDefinition::class)]);

        static::assertSame(['simple'], $provider->getEntityNames(DefinitionService::STORE_API));
        static::assertTrue($this->cache->hasItem(OpenApiEntitySchemaProvider::STORE_API_SCHEMA_NAMES_CACHE_KEY));

        // Another provider takes the cached names and does not read its own Store API document.
        $other = $this->createProvider([$this->definition(SimpleDefinition::class)], storeApiPaths: 'store-paths-simple-only');
        static::assertSame(['simple'], $other->getEntityNames(DefinitionService::STORE_API));
    }

    public function testStoreApiSchemaWithoutOverlayIsGenerated(): void
    {
        $provider = $this->createProvider([$this->definition(SimpleDefinition::class)]);

        $schemas = $provider->getSchema(DefinitionService::STORE_API, 'simple');

        static::assertIsArray($schemas);
        static::assertSame('string', $schemas['Simple']['properties']['stringField']['type']);
    }

    public function testAnEmptyStoreApiOverlayWithoutExtensionsLeavesNoSchema(): void
    {
        $provider = $this->createProvider([$this->definition(SimpleDefinition::class)], overlay: 'store-empty');

        static::assertNull($provider->getSchema(DefinitionService::STORE_API, 'simple'));
    }

    public function testStoreApiOverlayOwnsTheEntityAndRequiredListsOnlyNameExistingProperties(): void
    {
        $provider = $this->createProvider([$this->definition(SimpleDefinition::class)], overlay: 'store-owned');

        $schema = $provider->getSchema(DefinitionService::STORE_API, 'simple')['Simple'] ?? null;

        static::assertIsArray($schema);
        static::assertSame(['handWritten'], $schema['required']);
        static::assertArrayNotHasKey('required', $schema['properties']['nested']);
        static::assertSame('string', $schema['properties']['handWritten']['type']);
        // The hand-written schema replaces the generated base fields in the Store API.
        static::assertArrayNotHasKey('stringField', $schema['properties']);
    }

    /**
     * @param list<EntityDefinition> $definitions
     * @param string $overlay the fixture directory of the hand-written schemas, none if it does not exist
     * @param list<Bundle> $bundles
     * @param string $storeApiPaths the fixture directory of the Store API document whose paths reference the entity schemas
     */
    private function createProvider(
        array $definitions,
        ?DefinitionInstanceRegistry $admin = null,
        ?SalesChannelDefinitionInstanceRegistry $store = null,
        string $overlay = 'none',
        array $bundles = [],
        string $storeApiPaths = 'store-paths',
    ): OpenApiEntitySchemaProvider {
        $schemaBuilder = new OpenApiDefinitionSchemaBuilder();
        $bundleSchemaPaths = new BundleSchemaPathCollection($bundles);

        return new OpenApiEntitySchemaProvider(
            $admin ?? $this->registry($definitions),
            $store ?? $this->salesChannelRegistry($definitions),
            $schemaBuilder,
            $bundleSchemaPaths,
            ['Framework' => ['path' => self::OVERLAY_FIXTURES . $overlay]],
            $this->cache,
            new StoreApiGenerator(
                new OpenApiSchemaBuilder('6.7.0.0'),
                $schemaBuilder,
                ['Framework' => ['path' => self::OVERLAY_FIXTURES . $storeApiPaths]],
                $bundleSchemaPaths,
            ),
        );
    }

    /**
     * @param class-string<EntityDefinition> $class
     */
    private function definition(string $class): EntityDefinition
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [SimpleDefinition::class, SimpleExtendedDefinition::class],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        );

        return $registry->get($class);
    }

    /**
     * @param non-empty-string $name
     */
    private function namedDefinition(string $name): EntityDefinition
    {
        $definition = new class($name) extends EntityDefinition {
            /**
             * @param non-empty-string $name
             */
            public function __construct(private readonly string $name)
            {
            }

            public function getEntityName(): string
            {
                return $this->name;
            }

            protected function defineFields(): FieldCollection
            {
                return new FieldCollection();
            }

            protected function defaultFields(): array
            {
                return [];
            }
        };
        $definition->compile(static::createStub(DefinitionInstanceRegistry::class));

        return $definition;
    }

    /**
     * @param list<EntityDefinition> $definitions
     */
    private function registry(array $definitions): DefinitionInstanceRegistry
    {
        $registry = static::createStub(DefinitionInstanceRegistry::class);
        $this->stubRegistry($registry, $definitions);

        return $registry;
    }

    /**
     * @param list<EntityDefinition> $definitions
     */
    private function salesChannelRegistry(array $definitions): SalesChannelDefinitionInstanceRegistry
    {
        $registry = static::createStub(SalesChannelDefinitionInstanceRegistry::class);
        $this->stubRegistry($registry, $definitions);

        return $registry;
    }

    /**
     * @param DefinitionInstanceRegistry&Stub $registry
     * @param list<EntityDefinition> $definitions
     */
    private function stubRegistry(DefinitionInstanceRegistry $registry, array $definitions): void
    {
        $byName = [];
        foreach ($definitions as $definition) {
            $byName[$definition->getEntityName()] = $definition;
        }

        $registry->method('getDefinitions')->willReturn($definitions);
        $registry->method('has')->willReturnCallback(static fn (string $name): bool => isset($byName[$name]));
        $registry->method('getByEntityName')->willReturnCallback(static fn (string $name): EntityDefinition => $byName[$name]);
    }
}
