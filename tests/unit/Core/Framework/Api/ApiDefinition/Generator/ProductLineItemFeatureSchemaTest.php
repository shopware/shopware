<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator;

use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductFeatureSet\ProductFeatureSetDefinition;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApiFileLoader;
use Shopware\Core\Framework\Log\Package;

/**
 * Validates the entries of `features` in the Store API product line item payload, which `ProductFeatureBuilder` writes.
 *
 * @internal
 */
#[Package('framework')]
#[CoversNothing]
class ProductLineItemFeatureSchemaTest extends TestCase
{
    private const SCHEMA_ID = 'https://shopware.test/store-api.json';

    private const FEATURE_SCHEMA_POINTER = '#/components/schemas/ProductLineItemPayload/properties/features/items';

    #[DataProvider('featureTypeProvider')]
    public function testAcceptsEveryFeatureTypeOfTheFeatureSet(string $type): void
    {
        $feature = (object) ['label' => 'Material', 'value' => 'Cotton', 'type' => $type];

        static::assertNull(self::createSchemaValidator()->validate($feature, self::SCHEMA_ID . self::FEATURE_SCHEMA_POINTER)->error());
    }

    public function testRejectsAnUnknownFeatureType(): void
    {
        $feature = (object) ['label' => 'Material', 'value' => 'Cotton', 'type' => 'unknown'];

        static::assertNotNull(self::createSchemaValidator()->validate($feature, self::SCHEMA_ID . self::FEATURE_SCHEMA_POINTER)->error());
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function featureTypeProvider(): \Generator
    {
        yield 'product field' => [ProductFeatureSetDefinition::TYPE_PRODUCT_ATTRIBUTE];
        yield 'property' => [ProductFeatureSetDefinition::TYPE_PRODUCT_PROPERTY];
        yield 'custom field' => [ProductFeatureSetDefinition::TYPE_PRODUCT_CUSTOM_FIELD];
        yield 'reference price' => [ProductFeatureSetDefinition::TYPE_PRODUCT_REFERENCE_PRICE];
    }

    private static function createSchemaValidator(): Validator
    {
        $schemaDir = \dirname(__DIR__, 7) . '/src/Core/Framework/Api/ApiDefinition/Generator/Schema/StoreApi';
        $spec = (new OpenApiFileLoader([$schemaDir]))->loadOpenapiSpecification();

        $validator = new Validator();
        $validator->resolver()?->registerRaw(json_decode((string) json_encode($spec), false, 512, \JSON_THROW_ON_ERROR), self::SCHEMA_ID);

        return $validator;
    }
}
