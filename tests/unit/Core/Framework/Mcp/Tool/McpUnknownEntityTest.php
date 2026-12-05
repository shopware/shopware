<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Tool;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\Aggregate\CustomerAddress\CustomerAddressDefinition;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductCategory\ProductCategoryDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturer\ProductManufacturerDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductManufacturerTranslation\ProductManufacturerTranslationDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductPrice\ProductPriceDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Tool\McpUnknownEntity;
use Shopware\Core\System\Tax\Aggregate\TaxRule\TaxRuleDefinition;
use Shopware\Core\System\Tax\TaxDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpUnknownEntity::class)]
class McpUnknownEntityTest extends TestCase
{
    #[DataProvider('names')]
    public function testSuggestsTheEntityTheCallerMeant(string $entity, ?string $expected): void
    {
        $registry = new StaticDefinitionInstanceRegistry(
            [
                ProductDefinition::class,
                ProductManufacturerDefinition::class,
                ProductManufacturerTranslationDefinition::class,
                ProductCategoryDefinition::class,
                CategoryDefinition::class,
                CustomerAddressDefinition::class,
                ProductPriceDefinition::class,
                TaxDefinition::class,
                TaxRuleDefinition::class,
            ],
            static::createStub(ValidatorInterface::class),
            static::createStub(EntityWriteGatewayInterface::class),
        );

        static::assertSame($expected, McpUnknownEntity::suggest($registry, $entity));
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function names(): iterable
    {
        yield 'short name of a prefixed entity' => ['manufacturer', 'product_manufacturer'];
        yield 'plural of a prefixed entity' => ['manufacturers', 'product_manufacturer'];
        yield 'plural with -ies' => ['categories', 'category'];
        yield 'plural with -es' => ['taxes', 'tax'];
        yield 'plural with -s' => ['products', 'product'];
        yield 'case and separators' => ['Customer-Address', 'customer_address'];
        yield 'camel case' => ['productManufacturer', 'product_manufacturer'];
        yield 'a field after its entity names the entity before an entity a typo away' => ['tax_rate', 'tax'];
        yield 'the plural of a field after its entity' => ['tax_rates', 'tax'];
        yield 'a field after the longest entity it reads as' => ['product_manufacturer_id', 'product_manufacturer'];
        yield 'an entity that reads as an entity and its field is itself' => ['product_price', 'product_price'];
        yield 'typo' => ['prodcut', 'product'];
        yield 'translation entities are no guess' => ['translation', null];
        yield 'plural of a mapping entity' => ['product_categories', 'product_category'];
        yield 'typo of a mapping entity' => ['prodcut_category', 'product_category'];
        yield 'longer than any table name' => [str_repeat('product', 10), null];
        yield 'nothing close' => ['carrier_label', null];
        yield 'empty' => ['  ', null];
    }

    public function testMessageNamesTheSuggestion(): void
    {
        static::assertSame(
            'Entity "manufacturer" not found. Did you mean "product_manufacturer"? Use the shopware://entities resource for available entity names.',
            McpUnknownEntity::message('manufacturer', 'product_manufacturer'),
        );
        static::assertSame(
            'Entity "x" not found. Use the shopware://entities resource for available entity names.',
            McpUnknownEntity::message('x', null),
        );
    }
}
