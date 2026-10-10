<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\DataAbstractionLayer\Dbal\FieldAccessorBuilder;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\FieldAccessorBuilder\PriceFieldAccessorBuilder;
use Shopware\Core\Framework\DataAbstractionLayer\Field\PriceField;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
class PriceFieldAccessorBuilderTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    protected PriceFieldAccessorBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = static::getContainer()->get(PriceFieldAccessorBuilder::class);
    }

    public function testWithPriceAccessor(): void
    {
        $priceField = new PriceField('price', 'price');
        $context = Context::createDefaultContext();

        $sql = $this->builder->buildAccessor('product', $priceField, $context, 'price');

        static::assertSame('(ROUND((ROUND(CAST((COALESCE((JSON_UNQUOTE(JSON_EXTRACT(`product`.`price`, "$.cb7d2554b0ce847cd82f3ac9bd1c0dfca.gross")) + 0.0))) as DECIMAL(30, 20)), 2)) * 100, 0) / 100)', $sql);
    }

    public function testWithListPriceAccessor(): void
    {
        $priceField = new PriceField('price', 'price');
        $context = Context::createDefaultContext();

        $sql = $this->builder->buildAccessor('product', $priceField, $context, 'price.listPrice');

        static::assertSame('(ROUND((ROUND(CAST((COALESCE((JSON_UNQUOTE(JSON_EXTRACT(`product`.`price`, "$.cb7d2554b0ce847cd82f3ac9bd1c0dfca.listPrice.gross")) + 0.0))) as DECIMAL(30, 20)), 2)) * 100, 0) / 100)', $sql);
    }

    public function testWithPercentageAccessor(): void
    {
        $priceField = new PriceField('price', 'price');
        $context = Context::createDefaultContext();

        $sql = $this->builder->buildAccessor('product', $priceField, $context, 'price.percentage');

        static::assertSame('(100 - (ROUND((ROUND(CAST((COALESCE((JSON_UNQUOTE(JSON_EXTRACT(`product`.`price`, "$.cb7d2554b0ce847cd82f3ac9bd1c0dfca.percentage.gross")) + 0.0),IF(`product`.`price` IS NULL, NULL, 0))) as DECIMAL(30, 20)), 2)) * 100, 0) / 100))', $sql);
    }

    public function testPercentageOfAVariantIsReadFromThePriceItInherits(): void
    {
        $products = [
            'reduced parent' => Uuid::randomHex(),
            'variant of the reduced parent' => Uuid::randomHex(),
            'parent without list price' => Uuid::randomHex(),
            'variant of the parent without list price' => Uuid::randomHex(),
        ];
        $this->createProduct($products['reduced parent'], gross: 75.0, listGross: 100.0, variantId: $products['variant of the reduced parent']);
        $this->createProduct($products['parent without list price'], gross: 95.0, listGross: null, variantId: $products['variant of the parent without list price']);

        static::assertSame(
            ['reduced parent', 'variant of the reduced parent'],
            $this->searchProducts($products, new RangeFilter('product.price.percentage', [RangeFilter::LTE => 90]))
        );
        static::assertSame(
            ['parent without list price', 'variant of the parent without list price'],
            $this->searchProducts($products, new EqualsFilter('product.price.percentage', 100))
        );
    }

    public function testProductWithoutAdvancedPricesHasNoPercentageOnThem(): void
    {
        $products = [
            'without advanced prices' => Uuid::randomHex(),
            'advanced price without list price' => Uuid::randomHex(),
        ];
        $this->createProduct($products['without advanced prices'], gross: 95.0, listGross: null);
        $this->createProduct($products['advanced price without list price'], gross: 75.0, listGross: 100.0, advancedPrices: [[
            'quantityStart' => 1,
            'rule' => ['name' => 'Advanced price', 'priority' => 1],
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 60.0, 'net' => 60.0, 'linked' => false]],
        ]]);

        static::assertSame(
            ['advanced price without list price'],
            $this->searchProducts($products, new EqualsFilter('product.prices.price.percentage', 100))
        );
    }

    /**
     * @param array<string, string> $products
     *
     * @return list<string>
     */
    private function searchProducts(array $products, Filter $filter): array
    {
        $context = Context::createDefaultContext();
        $context->setConsiderInheritance(true);

        $criteria = new Criteria(array_values($products));
        $criteria->addFilter($filter);

        $ids = static::getContainer()->get('product.repository')->searchIds($criteria, $context)->getIds();

        return array_keys(array_intersect($products, $ids));
    }

    /**
     * @param list<array<string, mixed>> $advancedPrices
     */
    private function createProduct(string $id, float $gross, ?float $listGross, ?string $variantId = null, array $advancedPrices = []): void
    {
        $price = ['currencyId' => Defaults::CURRENCY, 'gross' => $gross, 'net' => $gross, 'linked' => false];
        if ($listGross !== null) {
            $price['listPrice'] = ['gross' => $listGross, 'net' => $listGross, 'linked' => false];
        }

        static::getContainer()->get('product.repository')->create([[
            'id' => $id,
            'productNumber' => $id,
            'name' => 'Price percentage ' . $id,
            'stock' => 10,
            'price' => [$price],
            'prices' => $advancedPrices,
            'tax' => ['name' => 'test', 'taxRate' => 19],
            'children' => $variantId === null ? [] : [['id' => $variantId, 'productNumber' => $variantId, 'stock' => 10]],
        ]], Context::createDefaultContext());
    }
}
