<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Promotion\Cart\Discount\Calculator;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\LineItem\Group\LineItemQuantity;
use Shopware\Core\Checkout\Cart\LineItem\Group\LineItemQuantityCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemFlatCollection;
use Shopware\Core\Checkout\Cart\Price\AbsolutePriceCalculator;
use Shopware\Core\Checkout\Cart\Price\AmountCalculator;
use Shopware\Core\Checkout\Cart\Price\CashRounding;
use Shopware\Core\Checkout\Cart\Price\GrossPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\NetPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\QuantityPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\Struct\AbsolutePriceDefinition;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\PriceCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Tax\PercentageTaxRuleBuilder;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRule;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Cart\Tax\TaxCalculator;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Calculator\DiscountFixedUnitPriceCalculator;
use Shopware\Core\Checkout\Promotion\Cart\Discount\DiscountLineItem;
use Shopware\Core\Checkout\Promotion\Cart\Discount\DiscountPackage;
use Shopware\Core\Checkout\Promotion\Cart\Discount\DiscountPackageCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(DiscountFixedUnitPriceCalculator::class)]
class DiscountFixedUnitPriceCalculatorTest extends TestCase
{
    private QuantityPriceCalculator $quantityPriceCalculator;

    private SalesChannelContext $context;

    protected function setUp(): void
    {
        $rounding = new CashRounding();
        $taxCalculator = new TaxCalculator();

        $this->quantityPriceCalculator = new QuantityPriceCalculator(
            new GrossPriceCalculator($taxCalculator, $rounding),
            new NetPriceCalculator($taxCalculator, $rounding),
        );
        $this->context = Generator::generateSalesChannelContext();
    }

    /**
     * @param list<array{price: float, taxRate: float}> $items
     * @param array<int, float> $expectedDiscountByTaxRate
     */
    #[DataProvider('taxRateProvider')]
    public function testSplitsTaxesByTheDiscountOfTheItems(array $items, float $expectedDiscount, array $expectedDiscountByTaxRate): void
    {
        $price = $this->calculateDiscount($this->createPackages($items));

        static::assertSame($expectedDiscount, $price->getTotalPrice());
        static::assertSame(
            $expectedDiscountByTaxRate,
            $price->getCalculatedTaxes()->map(static fn (CalculatedTax $tax): float => $tax->getPrice())
        );
    }

    public function testTaxesAreAddedToTheDiscountForNetCustomers(): void
    {
        $this->context->setTaxState(CartPrice::TAX_STATE_NET);
        $packages = $this->createPackages([['price' => 100.0, 'taxRate' => 19.0], ['price' => 20.0, 'taxRate' => 7.0]]);

        $discount = $this->calculateDiscount($packages);

        static::assertSame(-100.0, $discount->getTotalPrice());
        static::assertSame(
            [19 => -17.1, 7 => -0.7],
            $discount->getCalculatedTaxes()->map(static fn (CalculatedTax $tax): float => $tax->getTax())
        );

        $amountCalculator = new AmountCalculator(new CashRounding(), new PercentageTaxRuleBuilder(), new TaxCalculator());
        $prices = $packages->getAffectedPrices();
        $prices->add($discount);
        $cartPrice = $amountCalculator->calculate($prices, new PriceCollection(), $this->context);

        static::assertSame(20.0, $cartPrice->getNetPrice());
        static::assertSame(22.6, $cartPrice->getTotalPrice(), 'Two items for 10 EUR with 19% and 7% on top');
    }

    /**
     * @return iterable<string, array{list<array{price: float, taxRate: float}>, float, array<int, float>}>
     */
    public static function taxRateProvider(): iterable
    {
        yield 'all items cost the fixed price afterwards' => [
            [['price' => 100.0, 'taxRate' => 19.0], ['price' => 20.0, 'taxRate' => 7.0]],
            -100.0,
            [19 => -90.0, 7 => -10.0],
        ];
        yield 'cheaper items have no share of the discount' => [
            [['price' => 100.0, 'taxRate' => 19.0], ['price' => 5.0, 'taxRate' => 7.0]],
            -90.0,
            [19 => -90.0],
        ];
        yield 'no item is more expensive than the fixed price' => [
            [['price' => 10.0, 'taxRate' => 19.0], ['price' => 5.0, 'taxRate' => 7.0]],
            0.0,
            [],
        ];
    }

    private function calculateDiscount(DiscountPackageCollection $packages): CalculatedPrice
    {
        $calculator = new DiscountFixedUnitPriceCalculator(
            new AbsolutePriceCalculator($this->quantityPriceCalculator, new PercentageTaxRuleBuilder())
        );
        $discount = new DiscountLineItem(
            'fixed unit price promotion',
            new AbsolutePriceDefinition(10.0),
            ['discountScope' => 'cart', 'discountType' => 'fixed_unit'],
            null
        );

        return $calculator->calculate($discount, $packages, $this->context)->getPrice();
    }

    /**
     * @param list<array{price: float, taxRate: float}> $items
     */
    private function createPackages(array $items): DiscountPackageCollection
    {
        $quantities = [];
        $lineItems = [];

        foreach ($items as $item) {
            $lineItem = new LineItem(Uuid::randomHex(), LineItem::PRODUCT_LINE_ITEM_TYPE);
            $lineItem->setPrice($this->quantityPriceCalculator->calculate(
                new QuantityPriceDefinition($item['price'], new TaxRuleCollection([new TaxRule($item['taxRate'])])),
                $this->context
            ));

            $quantities[] = new LineItemQuantity($lineItem->getId(), 1);
            $lineItems[] = $lineItem;
        }

        $package = new DiscountPackage(new LineItemQuantityCollection($quantities));
        $package->setCartItems(new LineItemFlatCollection($lineItems));

        return new DiscountPackageCollection([$package]);
    }
}
