<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\DocumentV2\Template\View;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\DocumentV2\DocumentV2Exception;
use Shopware\Core\Checkout\DocumentV2\Template\Enum\TaxCategory;
use Shopware\Core\Checkout\DocumentV2\Template\View\LineItemView;
use Shopware\Core\Checkout\DocumentV2\Template\View\TaxExemptionView;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(LineItemView::class)]
class LineItemViewTest extends TestCase
{
    public function testAnExemptionDecidesTheTaxCategory(): void
    {
        $taxExemption = new TaxExemptionView(TaxCategory::INTRA_COMMUNITY_SUPPLY, 'FR12345678901', new OrderAddressEntity());

        $product = $this->createProductLineItem('p-1', 'Widget');
        $credit = $this->createCreditLineItem('Credit', new CalculatedPrice(10.0, 10.0, new CalculatedTaxCollection(), new TaxRuleCollection()));

        $views = [
            ...LineItemView::listFromOrder($this->createOrder(CartPrice::TAX_STATE_FREE, [$product]), taxExemption: $taxExemption),
            ...LineItemView::listFromCreditItems($this->createOrder(CartPrice::TAX_STATE_FREE, [$credit]), $taxExemption),
        ];

        static::assertCount(2, $views);
        foreach ($views as $view) {
            static::assertSame(TaxCategory::INTRA_COMMUNITY_SUPPLY, $view->taxCategory);
        }
    }

    public function testListFromOrderNumbersProductLineItemsAndComputesNet(): void
    {
        $order = $this->createOrder(CartPrice::TAX_STATE_GROSS, [
            $this->createProductLineItem('p-1', 'Widget', quantity: 2, total: 119.0, tax: 19.0, rate: 19.0),
        ]);

        $views = LineItemView::listFromOrder($order);

        static::assertCount(1, $views);

        $view = $views[0];
        static::assertSame('1', $view->lineId);
        static::assertSame('Widget', $view->name);
        static::assertSame(2.0, $view->quantity);
        static::assertSame(50.0, $view->netUnitPrice);
        static::assertSame(100.0, $view->lineTotal);
        static::assertSame(TaxCategory::STANDARD_RATE, $view->taxCategory);
        static::assertSame(19.0, $view->taxRate);
    }

    public function testListFromOrderKeepsNetPriceUnchangedWhenCartIsNet(): void
    {
        $order = $this->createOrder(CartPrice::TAX_STATE_NET, [
            $this->createProductLineItem('p-1', 'Widget', tax: 19.0, rate: 19.0),
        ]);

        $view = LineItemView::listFromOrder($order)[0];

        static::assertSame(100.0, $view->lineTotal);
        static::assertSame(100.0, $view->netUnitPrice);
    }

    public function testListFromOrderUsesZeroRatedForZeroTaxRate(): void
    {
        $order = $this->createOrder(CartPrice::TAX_STATE_NET, [
            $this->createProductLineItem('p-1', 'Free Sample', total: 0.0),
        ]);

        $view = LineItemView::listFromOrder($order)[0];

        static::assertSame(TaxCategory::ZERO_RATED, $view->taxCategory);
        static::assertSame(0.0, $view->taxRate);
    }

    public function testListFromOrderSkipsPromotionAndCreditLineItems(): void
    {
        $order = $this->createOrder(CartPrice::TAX_STATE_NET, [
            $this->createProductLineItem('p-1', 'Widget'),
            $this->createLineItemOfType(LineItem::PROMOTION_LINE_ITEM_TYPE, 'PROMO'),
            $this->createLineItemOfType(LineItem::CREDIT_LINE_ITEM_TYPE, 'Credit'),
        ]);

        $views = LineItemView::listFromOrder($order);

        static::assertCount(1, $views);
        static::assertSame('1', $views[0]->lineId);
    }

    public function testListFromOrderIncludesCustomLineItems(): void
    {
        $custom = $this->createLineItemOfType(LineItem::CUSTOM_LINE_ITEM_TYPE, 'Custom');
        $custom->setPrice(new CalculatedPrice(
            10.0,
            10.0,
            new CalculatedTaxCollection(),
            new TaxRuleCollection(),
        ));

        $order = $this->createOrder(CartPrice::TAX_STATE_NET, [$custom]);

        $views = LineItemView::listFromOrder($order);

        static::assertCount(1, $views);
        static::assertSame('Custom', $views[0]->name);
    }

    public function testListFromOrderIncludesNestedProductLineItems(): void
    {
        $container = $this->createLineItemOfType(LineItem::CONTAINER_LINE_ITEM, 'Bundle');
        $container->setChildren(new OrderLineItemCollection([
            $this->createProductLineItem('p-child', 'Nested widget', position: 2),
        ]));

        $views = LineItemView::listFromOrder($this->createOrder(CartPrice::TAX_STATE_NET, [$container]));

        static::assertCount(1, $views);
        static::assertSame('1-2', $views[0]->lineId);
        static::assertSame('Nested widget', $views[0]->name);
    }

    public function testListFromOrderKeepsFullParentPositionPathForDeeplyNestedLineItems(): void
    {
        $child = $this->createLineItemOfType(LineItem::CONTAINER_LINE_ITEM, 'Nested bundle', position: 2);
        $child->setChildren(new OrderLineItemCollection([
            $this->createProductLineItem('p-grand-child', 'Deep widget', position: 3),
        ]));

        $container = $this->createLineItemOfType(LineItem::CONTAINER_LINE_ITEM, 'Bundle');
        $container->setChildren(new OrderLineItemCollection([$child]));

        $views = LineItemView::listFromOrder($this->createOrder(CartPrice::TAX_STATE_NET, [$container]));

        static::assertCount(1, $views);
        static::assertSame('1-2-3', $views[0]->lineId);
    }

    public function testListFromOrderCarriesProductMetadata(): void
    {
        $product = new ProductEntity();
        $product->setUniqueIdentifier(Uuid::randomHex());
        $product->setProductNumber('SKU-1');
        $product->setEan('1234567890123');

        $lineItem = $this->createProductLineItem('p-1', 'Widget');
        $lineItem->setProduct($product);

        $view = LineItemView::listFromOrder($this->createOrder(CartPrice::TAX_STATE_NET, [$lineItem]))[0];

        static::assertSame('SKU-1', $view->productNumber);
        static::assertSame('1234567890123', $view->ean);
    }

    #[DataProvider('productNumberProvider')]
    public function testListFromOrderUsesTheProductNumberFromThePayload(mixed $productNumber, string $expectedProductNumber): void
    {
        $product = new ProductEntity();
        $product->setUniqueIdentifier(Uuid::randomHex());
        $product->setProductNumber('SKU-NEW');

        $lineItem = $this->createProductLineItem('p-1', 'Widget');
        $lineItem->setPayload(['productNumber' => $productNumber]);
        $lineItem->setProduct($product);

        $view = LineItemView::listFromOrder($this->createOrder(CartPrice::TAX_STATE_NET, [$lineItem]))[0];

        static::assertSame($expectedProductNumber, $view->productNumber);
    }

    /**
     * @return iterable<string, array{productNumber: mixed, expectedProductNumber: string}>
     */
    public static function productNumberProvider(): iterable
    {
        yield 'text' => ['productNumber' => 'SKU-1', 'expectedProductNumber' => 'SKU-1'];
        yield 'number' => ['productNumber' => 1000, 'expectedProductNumber' => '1000'];
        yield 'missing number falls back to the product' => ['productNumber' => null, 'expectedProductNumber' => 'SKU-NEW'];
        yield 'unusable value falls back to the product' => ['productNumber' => ['SKU-1'], 'expectedProductNumber' => 'SKU-NEW'];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('unitCodeProvider')]
    public function testListFromOrderUsesTheUnitCodeFromThePayload(array $payload, string $expectedCode): void
    {
        $lineItem = $this->createProductLineItem('p-1', 'Widget');
        $lineItem->setPayload($payload);

        $view = LineItemView::listFromOrder($this->createOrder(CartPrice::TAX_STATE_NET, [$lineItem]))[0];

        static::assertSame($expectedCode, $view->unitCode);
    }

    /**
     * @return iterable<string, array{payload: array<string, mixed>, expectedCode: string}>
     */
    public static function unitCodeProvider(): iterable
    {
        yield 'code stored at order time is used' => ['payload' => ['uneceCode' => 'KGM'], 'expectedCode' => 'KGM'];
        yield 'order placed before the code existed falls back to piece' => ['payload' => ['productNumber' => 'SKU-1'], 'expectedCode' => 'H87'];
        yield 'product without a code falls back to piece' => ['payload' => ['uneceCode' => null], 'expectedCode' => 'H87'];
        yield 'code is used without a purchase unit' => ['payload' => ['uneceCode' => 'KGM', 'purchaseUnit' => null], 'expectedCode' => 'KGM'];
        yield 'code is used when one pack is exactly one unit' => ['payload' => ['uneceCode' => 'KGM', 'purchaseUnit' => 1.0], 'expectedCode' => 'KGM'];
        yield 'packed goods keep piece so the quantity still counts packs' => ['payload' => ['uneceCode' => 'KGM', 'purchaseUnit' => 0.5], 'expectedCode' => 'H87'];
    }

    public function testListFromOrderFallsBackToPieceForCustomLineItems(): void
    {
        $lineItem = $this->createLineItemOfType(LineItem::CUSTOM_LINE_ITEM_TYPE, 'Service');
        $lineItem->setPrice(new CalculatedPrice(10.0, 10.0, new CalculatedTaxCollection(), new TaxRuleCollection()));

        $view = LineItemView::listFromOrder($this->createOrder(CartPrice::TAX_STATE_NET, [$lineItem]))[0];

        static::assertSame('H87', $view->unitCode);
    }

    public function testListFromOrderIgnoresPurchaseUnitForBasisQuantity(): void
    {
        $product = new ProductEntity();
        $product->setUniqueIdentifier(Uuid::randomHex());
        $product->setProductNumber('SKU-1');
        $product->setPurchaseUnit(2.5);

        $lineItem = $this->createProductLineItem('p-1', 'Widget');
        $lineItem->setProduct($product);

        $view = LineItemView::listFromOrder($this->createOrder(CartPrice::TAX_STATE_NET, [$lineItem]))[0];

        static::assertSame(1.0, $view->basisQuantity);
    }

    public function testListFromOrderThrowsOnNegativeQuantityByDefault(): void
    {
        $item = $this->createLineItemOfType(LineItem::PRODUCT_LINE_ITEM_TYPE, 'Widget', 'p-1');
        $item->setQuantity(-2);
        $item->setPrice(new CalculatedPrice(
            10.0,
            -20.0,
            new CalculatedTaxCollection([new CalculatedTax(-3.19, 19.0, -20.0)]),
            new TaxRuleCollection(),
        ));

        $order = $this->createOrder(CartPrice::TAX_STATE_NET, [$item]);

        $this->expectExceptionObject(DocumentV2Exception::invalidOrderData(
            $order->getId(),
            'lineItem.quantity',
            'Line item "p-1" has negative quantity.',
        ));

        LineItemView::listFromOrder($order);
    }

    public function testListFromOrderThrowsOnZeroQuantityEvenWhenNegativeAllowed(): void
    {
        $item = $this->createLineItemOfType(LineItem::PRODUCT_LINE_ITEM_TYPE, 'Widget', 'p-1');
        $item->setQuantity(0);
        $item->setPrice(new CalculatedPrice(
            10.0,
            0.0,
            new CalculatedTaxCollection([new CalculatedTax(0.0, 19.0, 0.0)]),
            new TaxRuleCollection(),
        ));

        $order = $this->createOrder(CartPrice::TAX_STATE_NET, [$item]);

        $this->expectExceptionObject(DocumentV2Exception::invalidOrderData(
            $order->getId(),
            'lineItem.quantity',
            'Line item "p-1" has zero quantity.',
        ));

        LineItemView::listFromOrder($order, allowNegative: true);
    }

    public function testListFromOrderKeepsNetPricePositiveForNegativeQuantityWhenAllowed(): void
    {
        $item = $this->createLineItemOfType(LineItem::PRODUCT_LINE_ITEM_TYPE, 'Widget', 'p-1');
        $item->setQuantity(-2);
        $item->setPrice(new CalculatedPrice(
            10.0,
            -20.0,
            new CalculatedTaxCollection([new CalculatedTax(-3.19, 19.0, -20.0)]),
            new TaxRuleCollection(),
        ));

        $order = $this->createOrder(CartPrice::TAX_STATE_NET, [$item]);

        $views = LineItemView::listFromOrder($order, allowNegative: true);

        static::assertCount(1, $views);
        static::assertSame(-2.0, $views[0]->quantity);
        static::assertLessThan(0, $views[0]->lineTotal);
        static::assertGreaterThan(0, $views[0]->netUnitPrice);
    }

    public function testListFromCreditItemsEmitsOneViewPerTaxRowForAMultiRateCredit(): void
    {
        $credit = $this->createCreditLineItem('Refund', new CalculatedPrice(
            140.0,
            140.0,
            new CalculatedTaxCollection([
                new CalculatedTax(19.0, 19.0, 100.0),
                new CalculatedTax(7.0, 7.0, 40.0),
            ]),
            new TaxRuleCollection(),
        ));

        $views = LineItemView::listFromCreditItems($this->createOrder(CartPrice::TAX_STATE_NET, [$credit]));

        static::assertCount(2, $views);

        static::assertSame('1-1', $views[0]->lineId);
        static::assertSame(100.0, $views[0]->lineTotal);
        static::assertSame(19.0, $views[0]->taxRate);

        static::assertSame('1-2', $views[1]->lineId);
        static::assertSame(40.0, $views[1]->lineTotal);
        static::assertSame(7.0, $views[1]->taxRate);

        static::assertSame(140.0, $views[0]->lineTotal + $views[1]->lineTotal);
    }

    public function testListFromCreditItemsEmitsASingleUnsuffixedViewForOneTaxRow(): void
    {
        $credit = $this->createCreditLineItem('Refund', new CalculatedPrice(
            100.0,
            100.0,
            new CalculatedTaxCollection([new CalculatedTax(19.0, 19.0, 100.0)]),
            new TaxRuleCollection(),
        ));

        $views = LineItemView::listFromCreditItems($this->createOrder(CartPrice::TAX_STATE_NET, [$credit]));

        static::assertCount(1, $views);
        static::assertSame('1', $views[0]->lineId);
        static::assertSame(100.0, $views[0]->lineTotal);
        static::assertSame(100.0, $views[0]->netUnitPrice);
    }

    public function testListFromCreditItemsFallsBackToPieceWithoutCode(): void
    {
        $credit = $this->createCreditLineItem('Refund', new CalculatedPrice(10.0, 10.0, new CalculatedTaxCollection(), new TaxRuleCollection()));

        $views = LineItemView::listFromCreditItems($this->createOrder(CartPrice::TAX_STATE_NET, [$credit]));

        static::assertSame('H87', $views[0]->unitCode);
    }

    public function testListFromCreditItemsUsesTheUnitCodeFromThePayload(): void
    {
        $credit = $this->createCreditLineItem('Refund', new CalculatedPrice(10.0, 10.0, new CalculatedTaxCollection(), new TaxRuleCollection()));
        $credit->setPayload(['uneceCode' => 'KGM']);

        $views = LineItemView::listFromCreditItems($this->createOrder(CartPrice::TAX_STATE_NET, [$credit]));

        static::assertSame('KGM', $views[0]->unitCode);
    }

    public function testListFromCreditItemsUsesTheProductNumberFromThePayload(): void
    {
        $credit = $this->createCreditLineItem('Refund', new CalculatedPrice(10.0, 10.0, new CalculatedTaxCollection(), new TaxRuleCollection()));
        $credit->setPayload(['productNumber' => 1000]);

        $views = LineItemView::listFromCreditItems($this->createOrder(CartPrice::TAX_STATE_NET, [$credit]));

        static::assertSame('1000', $views[0]->productNumber);
    }

    public function testListFromCreditItemsSubtractsTaxPerRowForGrossOrders(): void
    {
        $credit = $this->createCreditLineItem('Refund', new CalculatedPrice(
            119.0,
            119.0,
            new CalculatedTaxCollection([new CalculatedTax(19.0, 19.0, 119.0)]),
            new TaxRuleCollection(),
        ));

        $views = LineItemView::listFromCreditItems($this->createOrder(CartPrice::TAX_STATE_GROSS, [$credit]));

        static::assertCount(1, $views);
        static::assertSame(100.0, $views[0]->lineTotal);
    }

    public function testListFromCreditItemsFallsBackToTheTotalWhenNoTaxRowExists(): void
    {
        $credit = $this->createCreditLineItem('Refund', new CalculatedPrice(
            50.0,
            50.0,
            new CalculatedTaxCollection(),
            new TaxRuleCollection(),
        ));

        $views = LineItemView::listFromCreditItems($this->createOrder(CartPrice::TAX_STATE_NET, [$credit]));

        static::assertCount(1, $views);
        static::assertSame('1', $views[0]->lineId);
        static::assertSame(50.0, $views[0]->lineTotal);
        static::assertSame(TaxCategory::ZERO_RATED, $views[0]->taxCategory);
    }

    public function testListFromCreditItemsIgnoresProductAndPromotionLineItems(): void
    {
        $order = $this->createOrder(CartPrice::TAX_STATE_NET, [
            $this->createProductLineItem('p-1', 'Widget'),
            $this->createLineItemOfType(LineItem::PROMOTION_LINE_ITEM_TYPE, 'PROMO'),
            $this->createCreditLineItem('Refund', new CalculatedPrice(
                30.0,
                30.0,
                new CalculatedTaxCollection([new CalculatedTax(0.0, 0.0, 30.0)]),
                new TaxRuleCollection(),
            )),
        ]);

        $views = LineItemView::listFromCreditItems($order);

        static::assertCount(1, $views);
        static::assertSame('Refund', $views[0]->name);
    }

    public function testListFromCreditItemsKeepsTheParentPositionPathForNestedCredits(): void
    {
        $credit = $this->createCreditLineItem('Refund', new CalculatedPrice(
            30.0,
            30.0,
            new CalculatedTaxCollection([new CalculatedTax(0.0, 0.0, 30.0)]),
            new TaxRuleCollection(),
        ), position: 2);

        $container = $this->createLineItemOfType(LineItem::CONTAINER_LINE_ITEM, 'Bundle');
        $container->setChildren(new OrderLineItemCollection([$credit]));

        $views = LineItemView::listFromCreditItems($this->createOrder(CartPrice::TAX_STATE_NET, [$container]));

        static::assertCount(1, $views);
        static::assertSame('1-2', $views[0]->lineId);
    }

    public function testListFromCreditItemsThrowsOnZeroQuantity(): void
    {
        $credit = $this->createCreditLineItem('Refund', new CalculatedPrice(
            0.0,
            0.0,
            new CalculatedTaxCollection([new CalculatedTax(0.0, 0.0, 0.0)]),
            new TaxRuleCollection(),
        ));
        $credit->setQuantity(0);

        $order = $this->createOrder(CartPrice::TAX_STATE_NET, [$credit]);

        $this->expectExceptionObject(DocumentV2Exception::invalidOrderData(
            $order->getId(),
            'lineItem.quantity',
            'Line item "credit" has zero quantity.',
        ));

        LineItemView::listFromCreditItems($order);
    }

    public function testListFromCreditItemsThrowsOnNegativeQuantity(): void
    {
        $credit = $this->createCreditLineItem('Refund', new CalculatedPrice(
            30.0,
            30.0,
            new CalculatedTaxCollection([new CalculatedTax(0.0, 0.0, 30.0)]),
            new TaxRuleCollection(),
        ));
        $credit->setQuantity(-1);

        $order = $this->createOrder(CartPrice::TAX_STATE_NET, [$credit]);

        $this->expectExceptionObject(DocumentV2Exception::invalidOrderData(
            $order->getId(),
            'lineItem.quantity',
            'Line item "credit" has negative quantity.',
        ));

        LineItemView::listFromCreditItems($order);
    }

    private function createCreditLineItem(
        string $label,
        CalculatedPrice $price,
        int $quantity = 1,
        int $position = 1,
    ): OrderLineItemEntity {
        $item = $this->createLineItemOfType(LineItem::CREDIT_LINE_ITEM_TYPE, $label, 'credit', $position);
        $item->setQuantity($quantity);
        $item->setPrice($price);

        return $item;
    }

    /**
     * @param list<OrderLineItemEntity> $lineItems
     */
    private function createOrder(string $taxState, array $lineItems): OrderEntity
    {
        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setPrice(new CartPrice(
            0.0,
            0.0,
            0.0,
            new CalculatedTaxCollection(),
            new TaxRuleCollection(),
            $taxState,
        ));
        $order->setLineItems(new OrderLineItemCollection($lineItems));

        return $order;
    }

    private function createProductLineItem(
        string $identifier,
        string $label,
        int $quantity = 1,
        float $total = 100.0,
        float $tax = 0.0,
        float $rate = 0.0,
        int $position = 1,
    ): OrderLineItemEntity {
        $item = $this->createLineItemOfType(LineItem::PRODUCT_LINE_ITEM_TYPE, $label, $identifier, $position);
        $item->setQuantity($quantity);
        $item->setPrice(new CalculatedPrice(
            $total / max($quantity, 1),
            $total,
            new CalculatedTaxCollection([new CalculatedTax($tax, $rate, $total)]),
            new TaxRuleCollection(),
            $quantity,
        ));

        return $item;
    }

    private function createLineItemOfType(
        string $type,
        string $label,
        string $identifier = 'item',
        int $position = 1,
    ): OrderLineItemEntity {
        $item = new OrderLineItemEntity();
        $item->setUniqueIdentifier(Uuid::randomHex());
        $item->setIdentifier($identifier);
        $item->setType($type);
        $item->setLabel($label);
        $item->setQuantity(1);
        $item->setPosition($position);

        return $item;
    }
}
