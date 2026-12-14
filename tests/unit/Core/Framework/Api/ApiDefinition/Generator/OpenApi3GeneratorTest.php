<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiDefinition\DefinitionService;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\BundleSchemaPathCollection;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiDefinitionSchemaBuilder;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiPathBuilder;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi\OpenApiSchemaBuilder;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApi3Generator;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\_fixtures\CustomBundleWithApiSchema\ShopwareBundleWithName;
use Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator\_fixtures\SimpleDefinition;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(OpenApi3Generator::class)]
class OpenApi3GeneratorTest extends TestCase
{
    private OpenApi3Generator $generator;

    private OpenApi3Generator $customApiGenerator;

    private ShopwareBundleWithName $customBundleSchemas;

    private StaticDefinitionInstanceRegistry $definitionRegistry;

    protected function setUp(): void
    {
        $this->generator = new OpenApi3Generator(
            new OpenApiSchemaBuilder('0.1.0'),
            new OpenApiPathBuilder(),
            new OpenApiDefinitionSchemaBuilder(),
            [
                'Framework' => ['path' => __DIR__ . '/_fixtures'],
            ],
            new BundleSchemaPathCollection([])
        );

        $this->customBundleSchemas = new ShopwareBundleWithName();
        $customBundlePathCollection = new BundleSchemaPathCollection([$this->customBundleSchemas]);

        $this->customApiGenerator = new OpenApi3Generator(
            new OpenApiSchemaBuilder('0.1.0'),
            new OpenApiPathBuilder(),
            new OpenApiDefinitionSchemaBuilder(),
            [
                'Framework' => ['path' => __DIR__ . '/_fixtures'],
            ],
            $customBundlePathCollection
        );

        $this->definitionRegistry = new StaticDefinitionInstanceRegistry(
            [
                SimpleDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class)
        );
    }

    public function testSchemaContainsCorrectPaths(): void
    {
        $schema = $this->generator->generate(
            $this->definitionRegistry->getDefinitions(),
            DefinitionService::API
        );
        $paths = $schema['paths'];

        static::assertArrayHasKey('get', $paths['/simple']);
        static::assertArrayHasKey('post', $paths['/simple']);
        static::assertArrayHasKey('get', $paths['/simple/{id}']);
        static::assertArrayHasKey('patch', $paths['/simple/{id}']);
        static::assertArrayHasKey('delete', $paths['/simple/{id}']);

        static::assertArrayHasKey('post', $paths['/_action/order_delivery/{orderDeliveryId}/state/{transition}']);
    }

    public function testSchemaListsJsonResponseFirst(): void
    {
        $schema = $this->generator->generate(
            $this->definitionRegistry->getDefinitions(),
            DefinitionService::API
        );

        foreach ([
            $schema['paths']['/simple']['get']['responses']['200'],
            $schema['paths']['/simple/{id}']['get']['responses']['200'],
            $schema['paths']['/search/simple']['post']['responses']['200'],
            $schema['components']['responses']['400'],
        ] as $response) {
            static::assertSame(['application/json', 'application/vnd.api+json'], array_keys($response['content']));
        }
    }

    public function testQueryReadOperationsHaveBodiesAndUniqueOperationIds(): void
    {
        $schema = $this->generator->generate($this->definitionRegistry->getDefinitions(), DefinitionService::API);
        $operationIds = [];

        foreach (['/simple', '/simple/{id}', '/search/simple', '/search-ids/simple', '/aggregate/simple'] as $path) {
            $operation = $schema['paths'][$path]['query'];
            static::assertIsArray($operation['requestBody'] ?? null, $path . ': ' . json_encode($operation));
            static::assertArrayHasKey('application/json', $operation['requestBody']['content']);
            static::assertArrayHasKey('200', $operation['responses']);
            foreach ($operation['parameters'] ?? [] as $parameter) {
                static::assertNotSame('query', $parameter['in'] ?? null);
            }
            $operationIds[] = $operation['operationId'];
            foreach (['get', 'post'] as $method) {
                if (isset($schema['paths'][$path][$method])) {
                    static::assertNotSame($schema['paths'][$path][$method]['operationId'], $operation['operationId']);
                }
            }
        }

        static::assertCount(5, array_unique($operationIds));
        static::assertSame('#/components/schemas/Criteria', $schema['paths']['/simple/{id}']['query']['requestBody']['content']['application/json']['schema']['$ref']);
        static::assertSame('integer', $schema['paths']['/search-ids/simple']['query']['responses']['200']['content']['application/json']['schema']['properties']['total']['type']);
    }

    public function testSchemaContainsCorrectEntities(): void
    {
        $schema = $this->generator->generate(
            $this->definitionRegistry->getDefinitions(),
            DefinitionService::API,
            'json',
            null
        );
        $entities = $schema['components']['schemas'];
        static::assertArrayHasKey('Simple', $entities);
        static::assertArrayHasKey('infoConfigResponse', $entities);
    }

    public function testSchemaBuilding(): void
    {
        $schema = $this->generator->getSchema(
            $this->definitionRegistry->getDefinitions()
        );

        static::assertArrayHasKey('simple', $schema);
    }

    public function testSchemaContainsCustomPathsOnly(): void
    {
        $schema = $this->customApiGenerator->generate(
            $this->definitionRegistry->getDefinitions(),
            DefinitionService::API,
            DefinitionService::TYPE_JSON_API,
            $this->customBundleSchemas->getName()
        );

        $paths = $schema['paths'];

        static::assertArrayHasKey('post', $paths['/search/guided-shopping-presentation']);
        static::assertArrayNotHasKey('/_action/order_delivery/{orderDeliveryId}/state/{transition}', $paths);
    }

    public function testSchemaContainsCustomEntitiesOnly(): void
    {
        $schema = $this->customApiGenerator->generate(
            $this->definitionRegistry->getDefinitions(),
            DefinitionService::API,
            DefinitionService::TYPE_JSON_API,
            $this->customBundleSchemas->getName()
        );

        $entities = $schema['components']['schemas'];
        static::assertArrayHasKey('Presentation', $entities);
        static::assertArrayHasKey('infoConfigResponse', $entities);
        static::assertSame('Experimental', $schema['tags'][0]['name'] ?? null);
    }
}
