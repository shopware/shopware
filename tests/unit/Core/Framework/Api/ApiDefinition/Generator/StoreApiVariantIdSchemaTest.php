<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\ApiDefinition\Generator;

use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiDefinition\Generator\OpenApiFileLoader;
use Shopware\Core\Framework\Log\Package;

/**
 * Validates the `variantId` of the Store API price schemas, which holds the id of the cheapest variant.
 *
 * @internal
 */
#[Package('framework')]
#[CoversNothing]
class StoreApiVariantIdSchemaTest extends TestCase
{
    private const SCHEMA_ID = 'https://shopware.test/store-api.json';

    #[DataProvider('variantIdSchemaProvider')]
    public function testAcceptsAnIdOrNull(string $schemaPointer): void
    {
        $validator = self::createSchemaValidator();

        static::assertNull($validator->validate('0190a1b2c3d47e8f9a0b1c2d3e4f5a6b', self::SCHEMA_ID . $schemaPointer)->error());
        static::assertNull($validator->validate(null, self::SCHEMA_ID . $schemaPointer)->error());
    }

    #[DataProvider('variantIdSchemaProvider')]
    public function testRejectsAValueThatIsNotAnId(string $schemaPointer): void
    {
        $error = self::createSchemaValidator()->validate('not-an-id', self::SCHEMA_ID . $schemaPointer)->error();

        static::assertNotNull($error);
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function variantIdSchemaProvider(): \Generator
    {
        yield 'reference price' => ['#/components/schemas/ReferencePrice/properties/variantId'];
        yield 'cart price reference' => ['#/components/schemas/CartPriceReference/properties/variantId'];
        yield 'cheapest price of a product' => ['#/components/schemas/Product/properties/calculatedCheapestPrice/properties/variantId'];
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
