<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Framework\Twig\Extension;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Composition\DiscountCompositionBuilder;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Storefront\Framework\Twig\Extension\AnalyticsPriceExtension;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(AnalyticsPriceExtension::class)]
class AnalyticsPriceExtensionTest extends TestCase
{
    private AnalyticsPriceExtension $extension;

    protected function setUp(): void
    {
        $this->extension = new AnalyticsPriceExtension(new DiscountCompositionBuilder());
    }

    public function testRegistersTheTemplateFunctions(): void
    {
        $names = [];
        foreach ($this->extension->getFunctions() as $function) {
            $names[] = $function->getName();
        }

        static::assertSame(['sw_analytics_unit_discounts', 'sw_analytics_amount'], $names);
    }

    public function testAddsUpTheDiscountsOfAllPromotionsPerUnit(): void
    {
        $lineItems = new LineItemCollection([
            new LineItem('shirt', LineItem::PRODUCT_LINE_ITEM_TYPE, quantity: 4),
            new LineItem('cap', LineItem::PRODUCT_LINE_ITEM_TYPE),
            new LineItem('socks', LineItem::PRODUCT_LINE_ITEM_TYPE),
            $this->createPromotion('percentage', [
                ['id' => 'shirt', 'quantity' => 4, 'discount' => 40.0],
                ['id' => 'cap', 'quantity' => 1, 'discount' => 5.0],
            ]),
            $this->createPromotion('partial', [
                ['id' => 'shirt', 'quantity' => 1, 'discount' => 10.0],
            ]),
        ]);

        static::assertSame(['shirt' => 12.5, 'cap' => 5.0], $this->extension->getUnitDiscounts($lineItems));
    }

    public function testReportsTheRoundedDiscountOfThePromotion(): void
    {
        $lineItems = new LineItemCollection([
            new LineItem('shirt', LineItem::PRODUCT_LINE_ITEM_TYPE),
            $this->createPromotion('percentage', [['id' => 'shirt', 'quantity' => 1, 'discount' => 1.22]], 1.2),
        ]);

        static::assertEqualsWithDelta(['shirt' => 1.2], $this->extension->getUnitDiscounts($lineItems), 0.0001);
    }

    public function testMatchesOrderLineItemsByTheIdOfTheCartLineItem(): void
    {
        $product = new OrderLineItemEntity();
        $product->setId('order-line-item');
        $product->setIdentifier('shirt');
        $product->setType(LineItem::PRODUCT_LINE_ITEM_TYPE);
        $product->setQuantity(2);

        $promotion = new OrderLineItemEntity();
        $promotion->setId('order-promotion');
        $promotion->setIdentifier('promotion');
        $promotion->setType(LineItem::PROMOTION_LINE_ITEM_TYPE);
        $promotion->setPayload(['composition' => [['id' => 'shirt', 'quantity' => 2, 'discount' => 20]]]);
        $promotion->setPrice($this->createDiscountPrice(20.0));

        static::assertSame(
            ['order-line-item' => 10.0],
            $this->extension->getUnitDiscounts(new OrderLineItemCollection([$product, $promotion])),
        );
    }

    public function testIgnoresPromotionsWithoutComposition(): void
    {
        $lineItems = new LineItemCollection([
            new LineItem('shirt', LineItem::PRODUCT_LINE_ITEM_TYPE),
            new LineItem('free-shipping', LineItem::PROMOTION_LINE_ITEM_TYPE),
        ]);

        static::assertSame([], $this->extension->getUnitDiscounts($lineItems));
    }

    public function testIgnoresLineItemsOfExtensions(): void
    {
        static::assertSame([], $this->extension->getUnitDiscounts([new ArrayStruct(['id' => 'quote-line-item'])]));
    }

    public function testReportsGrossAmountsWithoutTax(): void
    {
        $price = $this->createPrice(total: 242.0, tax: 42.0);

        static::assertEqualsWithDelta(100.0, $this->extension->getAmount(121.0, $price, CartPrice::TAX_STATE_GROSS), 0.0001);
        static::assertEqualsWithDelta(10.0, $this->extension->getAmount(12.1, $price, CartPrice::TAX_STATE_GROSS), 0.0001);
    }

    #[TestWith([CartPrice::TAX_STATE_NET])]
    #[TestWith([CartPrice::TAX_STATE_FREE])]
    public function testKeepsAmountsThatContainNoTax(string $taxStatus): void
    {
        static::assertSame(100.0, $this->extension->getAmount(100.0, $this->createPrice(total: 200.0, tax: 42.0), $taxStatus));
    }

    public function testKeepsTheAmountOfAFreeProduct(): void
    {
        static::assertSame(0.0, $this->extension->getAmount(0.0, $this->createPrice(total: 0.0, tax: 0.0), CartPrice::TAX_STATE_GROSS));
    }

    public function testKeepsTheAmountWithoutACalculatedPriceOrTaxStatus(): void
    {
        static::assertNull($this->extension->getAmount(null, null, CartPrice::TAX_STATE_GROSS));
        static::assertSame(10.0, $this->extension->getAmount(10.0, null, CartPrice::TAX_STATE_GROSS));
        static::assertSame(10.0, $this->extension->getAmount(10.0, $this->createPrice(total: 121.0, tax: 21.0), null));
    }

    /**
     * @deprecated tag:v6.8.0 - Remove with the feature flag
     */
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testReportsGrossAmountsBeforeTheMajor(): void
    {
        static::assertSame(121.0, $this->extension->getAmount(121.0, $this->createPrice(total: 121.0, tax: 21.0), CartPrice::TAX_STATE_GROSS));
    }

    /**
     * @param list<array{id: string, quantity: int, discount: float}> $composition
     */
    private function createPromotion(string $id, array $composition, ?float $discount = null): LineItem
    {
        return (new LineItem($id, LineItem::PROMOTION_LINE_ITEM_TYPE))
            ->setPayloadValue('composition', $composition)
            ->setPrice($this->createDiscountPrice($discount ?? array_sum(array_column($composition, 'discount'))));
    }

    private function createDiscountPrice(float $discount): CalculatedPrice
    {
        return new CalculatedPrice(-$discount, -$discount, new CalculatedTaxCollection(), new TaxRuleCollection());
    }

    private function createPrice(float $total, float $tax): CalculatedPrice
    {
        return new CalculatedPrice($total, $total, new CalculatedTaxCollection([new CalculatedTax($tax, 21, $total)]), new TaxRuleCollection());
    }
}
