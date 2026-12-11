<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\OpenApi;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiDefinition\DefinitionService;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\BundleSchemaPathCollection;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiDefinitionSchemaBuilder;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiEntitySchemaProvider;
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
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(OpenApiEntitySchemaProvider::class)]
class OpenApiEntitySchemaProviderTest extends TestCase
{
    private string $frameworkPath;

    private ArrayAdapter $cache;

    protected function setUp(): void
    {
        $this->frameworkPath = sys_get_temp_dir() . '/sw-openapi-entity-schema-' . bin2hex(random_bytes(6));
        $this->cache = new ArrayAdapter();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->frameworkPath);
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
        $this->writeOverlay('AdminApi', [
            'Simple' => [
                'description' => 'Hand-written description',
                'properties' => ['stringField' => ['description' => 'Overlay field description']],
            ],
        ]);
        $provider = $this->createProvider([$this->definition(SimpleDefinition::class)]);

        $schema = $provider->getSchema(DefinitionService::API, 'simple')['Simple'] ?? null;

        static::assertIsArray($schema);
        static::assertSame('Hand-written description', $schema['description']);
        static::assertSame('Overlay field description', $schema['properties']['stringField']['description']);
        static::assertSame('string', $schema['properties']['stringField']['type']);
        static::assertSame('integer', $schema['properties']['intField']['type']);
    }

    public function testOverlaysAreParsedOncePerApiAndCached(): void
    {
        $this->writeOverlay('AdminApi', ['Simple' => ['description' => 'first']]);
        $provider = $this->createProvider([$this->definition(SimpleDefinition::class)]);

        static::assertSame('first', $provider->getSchema(DefinitionService::API, 'simple')['Simple']['description'] ?? null);
        static::assertTrue($this->cache->hasItem(OpenApiEntitySchemaProvider::OVERLAY_CACHE_KEY_PREFIX . DefinitionService::API));
        static::assertFalse($this->cache->hasItem(OpenApiEntitySchemaProvider::OVERLAY_CACHE_KEY_PREFIX . DefinitionService::STORE_API));

        // Neither the in-memory copy nor the cache is refreshed by a changed file.
        $this->writeOverlay('AdminApi', ['Simple' => ['description' => 'second']]);
        $again = $provider->getSchema(DefinitionService::API, 'simple');
        static::assertSame('first', $again['Simple']['description']);

        $other = $this->createProvider([$this->definition(SimpleDefinition::class)]);
        static::assertSame('first', $other->getSchema(DefinitionService::API, 'simple')['Simple']['description'] ?? null);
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
        $this->writeOverlay('StoreApi', ['Simple' => []]);
        $provider = $this->createProvider([$this->definition(SimpleDefinition::class)]);

        static::assertNull($provider->getSchema(DefinitionService::STORE_API, 'simple'));
    }

    public function testStoreApiOverlayOwnsTheEntityAndRequiredListsOnlyNameExistingProperties(): void
    {
        $this->writeOverlay('StoreApi', [
            'Simple' => [
                'type' => 'object',
                'properties' => [
                    'handWritten' => ['type' => 'string'],
                    'nested' => [
                        'type' => 'object',
                        'required' => ['missing'],
                        'properties' => ['inner' => ['type' => 'string']],
                    ],
                ],
                'required' => ['handWritten', 'missing'],
            ],
        ]);
        $provider = $this->createProvider([$this->definition(SimpleDefinition::class)]);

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
     */
    private function createProvider(
        array $definitions,
        ?DefinitionInstanceRegistry $admin = null,
        ?SalesChannelDefinitionInstanceRegistry $store = null,
    ): OpenApiEntitySchemaProvider {
        return new OpenApiEntitySchemaProvider(
            $admin ?? $this->registry($definitions),
            $store ?? $this->salesChannelRegistry($definitions),
            new OpenApiDefinitionSchemaBuilder(),
            new BundleSchemaPathCollection([]),
            ['Framework' => ['path' => $this->frameworkPath]],
            $this->cache,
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

    /**
     * @param array<string, array<string, mixed>> $schemas
     */
    private function writeOverlay(string $folder, array $schemas): void
    {
        $directory = $this->frameworkPath . '/Api/ApiDefinition/Generator/Schema/' . $folder . '/components/schemas';
        (new Filesystem())->mkdir($directory);
        file_put_contents($directory . '/Overlay.json', json_encode(['components' => ['schemas' => $schemas]], \JSON_THROW_ON_ERROR));
    }
}
