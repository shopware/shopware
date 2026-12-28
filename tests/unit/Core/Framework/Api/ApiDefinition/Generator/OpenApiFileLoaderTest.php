<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApiFileLoader;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(OpenApiFileLoader::class)]
class OpenApiFileLoaderTest extends TestCase
{
    public function testMergingOfFiles(): void
    {
        $paths = [__DIR__ . '/_fixtures/Api/ApiDefinition/Generator/Schema/StoreApi'];
        $fsLoader = new OpenApiFileLoader($paths);

        $spec = $fsLoader->loadOpenapiSpecification();

        static::assertArrayHasKey('paths', $spec);
        static::assertArrayHasKey('components', $spec);
        static::assertArrayHasKey('/_action/order_delivery/{orderDeliveryId}/state/{transition}', $spec['paths']);
        static::assertArrayHasKey('schemas', $spec['components']);
        static::assertArrayHasKey('infoConfigResponse', $spec['components']['schemas']);
        static::assertArrayHasKey('JsonOverrideEntity', $spec['components']['schemas']);
        static::assertArrayHasKey('relationship', $spec['components']['schemas']);
    }

    public function testEmptyFileLoader(): void
    {
        $fsLoader = new OpenApiFileLoader([]);

        $spec = $fsLoader->loadOpenapiSpecification();

        static::assertSame(
            [
                'paths' => [],
                'components' => [],
                'tags' => [],
            ],
            $spec
        );
    }

    public function testSchemaOverrides(): void
    {
        $paths = [
            __DIR__ . '/_fixtures/Api/ApiDefinition/Generator/Schema/StoreApi',
            __DIR__ . '/_fixtures/BundleWithOverride/Resources/Schema/StoreApi',
        ];
        $fsLoader = new OpenApiFileLoader($paths);

        $spec = $fsLoader->loadOpenapiSpecification();

        static::assertSame('Override', $spec['paths']['/_action/order_delivery/{orderDeliveryId}/state/{transition}']['post']['description']);
    }

    public function testMergingFilesUsesDeterministicNameOrder(): void
    {
        $paths = [__DIR__ . '/_fixtures/Api/ApiDefinition/Generator/Schema/DeterministicOrder'];
        $fsLoader = new OpenApiFileLoader($paths);

        $spec = $fsLoader->loadOpenapiSpecification();

        static::assertSame('Sorted last', $spec['paths']['/deterministic']['get']['description']);
    }

    public function testTranslatesOpenApi30NullableToOpenApi31(): void
    {
        $paths = [__DIR__ . '/_fixtures/Api/ApiDefinition/Generator/Schema/Nullable'];
        $fsLoader = new OpenApiFileLoader($paths);

        $spec = $fsLoader->loadOpenapiSpecification();

        $properties = $spec['components']['schemas']['NullableFields']['properties'];
        $nullBranch = ['type' => 'null'];

        static::assertSame(['type' => ['string', 'null']], $properties['scalar']);
        static::assertSame(['type' => ['string', 'null'], 'enum' => ['', 'first', null]], $properties['enumeration']);
        static::assertSame(
            [
                'description' => 'A nullable reference',
                'oneOf' => [['$ref' => '#/components/schemas/Referenced'], $nullBranch],
            ],
            $properties['reference']
        );
        static::assertSame(
            [
                'type' => ['object', 'null'],
                'oneOf' => [['$ref' => '#/components/schemas/Referenced'], $nullBranch],
            ],
            $properties['typedReference']
        );
        static::assertSame(
            ['oneOf' => [['allOf' => [['$ref' => '#/components/schemas/Referenced']]], $nullBranch]],
            $properties['composed']
        );
        static::assertSame(
            ['oneOf' => [['type' => 'string'], ['type' => 'integer'], $nullBranch]],
            $properties['alternatives']
        );
        static::assertSame(['type' => 'string'], $properties['notNullable']);
        static::assertSame(['type' => 'boolean', 'example' => ['nullable' => true]], $properties['nullable']);
        static::assertSame(
            ['type' => ['object', 'null']],
            $spec['paths']['/nullable']['get']['responses']['default']['content']['application/json']['schema']
        );
    }
}
