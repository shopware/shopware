<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Cart\Promotion\Cart;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\Delivery\Struct\Delivery;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryCollection;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryDate;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryPositionCollection;
use Shopware\Core\Checkout\Cart\Delivery\Struct\ShippingLocation;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Price\PercentagePriceCalculator;
use Shopware\Core\Checkout\Cart\Price\QuantityPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\Struct\AbsolutePriceDefinition;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\PercentagePriceDefinition;
use Shopware\Core\Checkout\Cart\Price\Struct\PriceCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Promotion\Aggregate\PromotionDiscount\PromotionDiscountEntity;
use Shopware\Core\Checkout\Promotion\Aggregate\PromotionDiscountPrice\PromotionDiscountPriceCollection;
use Shopware\Core\Checkout\Promotion\Aggregate\PromotionDiscountPrice\PromotionDiscountPriceEntity;
use Shopware\Core\Checkout\Promotion\Cart\Error\PromotionNotEligibleError;
use Shopware\Core\Checkout\Promotion\Cart\PromotionDeliveryCalculator;
use Shopware\Core\Checkout\Promotion\Cart\PromotionItemBuilder;
use Shopware\Core\Checkout\Promotion\Cart\PromotionProcessor;
use Shopware\Core\Checkout\Promotion\PromotionEntity;
use Shopware\Core\Checkout\Shipping\ShippingMethodEntity;
use Shopware\Core\Content\Rule\RuleCollection;
use Shopware\Core\Content\Rule\RuleEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Rule;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\Stub\Rule\FalseRule;
use Shopware\Core\Test\Stub\Rule\TrueRule;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PromotionDeliveryCalculator::class)]
class PromotionDeliveryCalculatorTest extends TestCase
{
    private const CART_PROMOTION = 'cart-promotion';

    private const DELIVERY_PROMOTION = 'delivery-promotion';

    private IdsCollection $ids;

    private QuantityPriceCalculator&Stub $quantityPriceCalculator;

    private PercentagePriceCalculator&Stub $percentagePriceCalculator;

    private PromotionDeliveryCalculator $promotionDeliveryCalculator;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
        $this->quantityPriceCalculator = static::createStub(QuantityPriceCalculator::class);
        $this->percentagePriceCalculator = static::createStub(PercentagePriceCalculator::class);

        $this->promotionDeliveryCalculator = new PromotionDeliveryCalculator(
            $this->quantityPriceCalculator,
            $this->percentagePriceCalculator,
            static::createStub(PromotionItemBuilder::class)
        );
    }

    public function testNoDelivery(): void
    {
        $lineItems = new LineItem($this->ids->get('line-item-1'), LineItem::PRODUCT_LINE_ITEM_TYPE);
        $lineItems->setPriceDefinition(new AbsolutePriceDefinition(50.0));
        $lineItems->setLabel('Product');

        $promotion = $this->getDiscountItem()
            ->setPayloadValue('code', 'code-1');

        $cart = new Cart('promotion-test');
        $cart->addLineItems(new LineItemCollection([$lineItems]));

        $this->promotionDeliveryCalculator->calculate(
            new LineItemCollection([$promotion]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class)
        );

        static::assertCount(1, $cart->getLineItems());
    }

    public function testPromotionRequirement(): void
    {
        $this->quantityPriceCalculator
            ->method('calculate')
            ->willReturnCallback(static function (QuantityPriceDefinition $definition, SalesChannelContext $context): CalculatedPrice {
                return new CalculatedPrice($definition->getPrice(), $definition->getPrice(), new CalculatedTaxCollection(), new TaxRuleCollection());
            });

        $this->percentagePriceCalculator
            ->method('calculate')
            ->willReturnCallback(static function (float $percentage, PriceCollection $prices, SalesChannelContext $context): CalculatedPrice {
                $price = $prices->getTotalPriceAmount() * ($percentage / 100);

                return new CalculatedPrice($price, $price, new CalculatedTaxCollection(), new TaxRuleCollection());
            });

        $noRequirement = $this->getDiscountItem('no-requirement')
            ->setPayloadValue('code', 'code-1')
            ->setPayloadValue('value', -10.0)
            ->setPriceDefinition(new QuantityPriceDefinition(-10.0, new TaxRuleCollection(), 2));

        $falseRequirement = $this->getDiscountItem('false-requirement')
            ->setPayloadValue('code', 'code-1')
            ->setRequirement(new FalseRule())
            ->setPriceDefinition(new AbsolutePriceDefinition(-5.0));

        $trueRequirement = $this->getDiscountItem('true-requirement')
            ->setPayloadValue('code', 'code-1')
            ->setPayloadValue('discountType', PromotionDiscountEntity::TYPE_PERCENTAGE)
            ->setRequirement(new TrueRule())
            ->setPriceDefinition(new PercentagePriceDefinition(10));

        $delivery = new Delivery(
            new DeliveryPositionCollection(),
            new DeliveryDate(new \DateTimeImmutable(), new \DateTimeImmutable()),
            new ShippingMethodEntity(),
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(40.0, 40.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER
        );

        $cart = new Cart('promotion-test');
        $cart->setDeliveries(new DeliveryCollection([$delivery]));

        $this->promotionDeliveryCalculator->calculate(
            new LineItemCollection([$noRequirement, $falseRequirement, $trueRequirement]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class)
        );

        static::assertCount(3, $cart->getDeliveries());
        static::assertCount(3, $cart->getErrors());
        static::assertSame(26.0, $cart->getShippingCosts()->getTotalPrice());

        static::assertNotNull($cart->getErrors()->get('promotion-discount-added-no-requirement-discount'));
        static::assertNotNull($cart->getErrors()->get('promotion-discount-added-true-requirement-discount'));
        static::assertNotNull($cart->getErrors()->get('promotion-not-eligible-false-requirement'));
    }

    public function testDeliveryDiscountWithZeroFixedUnitValueRestoresPriceDefinition(): void
    {
        $this->quantityPriceCalculator
            ->method('calculate')
            ->willReturnCallback(static function (QuantityPriceDefinition $definition, SalesChannelContext $context): CalculatedPrice {
                return new CalculatedPrice($definition->getPrice(), $definition->getPrice(), new CalculatedTaxCollection(), new TaxRuleCollection());
            });

        // simulate a recalculation where the copied delivery discount line item
        // still carries a QuantityPriceDefinition that needs to be restored. A
        // "Fixed price per unit" discount with value "0" makes shipping free.
        $discount = $this->getDiscountItem('free-shipping')
            ->setPayloadValue('code', 'code-1')
            ->setPayloadValue('discountType', PromotionDiscountEntity::TYPE_FIXED_UNIT)
            ->setPayloadValue('value', '0')
            ->setPriceDefinition(new QuantityPriceDefinition(0, new TaxRuleCollection(), 1));

        $delivery = new Delivery(
            new DeliveryPositionCollection(),
            new DeliveryDate(new \DateTimeImmutable(), new \DateTimeImmutable()),
            new ShippingMethodEntity(),
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(5.0, 5.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER
        );

        $cart = new Cart('promotion-test');
        $cart->setDeliveries(new DeliveryCollection([$delivery]));

        $this->promotionDeliveryCalculator->calculate(
            new LineItemCollection([$discount]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class)
        );

        $priceDefinition = $discount->getPriceDefinition();
        static::assertInstanceOf(AbsolutePriceDefinition::class, $priceDefinition);
        static::assertSame(0.0, $priceDefinition->getPrice());
        static::assertSame(0.0, $cart->getShippingCosts()->getTotalPrice());
    }

    public function testDeliveryDiscountInOtherCurrencyRestoresPriceDefinitionFromPayloadValue(): void
    {
        $this->quantityPriceCalculator
            ->method('calculate')
            ->willReturnCallback(static function (QuantityPriceDefinition $definition, SalesChannelContext $context): CalculatedPrice {
                return new CalculatedPrice($definition->getPrice(), $definition->getPrice(), new CalculatedTaxCollection(), new TaxRuleCollection());
            });

        $currencyId = $this->ids->get('currency');

        $advancedPrice = new PromotionDiscountPriceEntity();
        $advancedPrice->setUniqueIdentifier($this->ids->get('advanced-price'));
        $advancedPrice->setCurrencyId($currencyId);
        $advancedPrice->setPrice(4.0);

        $promotion = new PromotionEntity();
        $promotion->setId('free-shipping');
        $promotion->setPriority(1);
        $promotion->setUseIndividualCodes(false);

        $promotionDiscount = new PromotionDiscountEntity();
        $promotionDiscount->setId($this->ids->get('discount'));
        $promotionDiscount->setType(PromotionDiscountEntity::TYPE_FIXED_UNIT);
        $promotionDiscount->setScope(PromotionDiscountEntity::SCOPE_DELIVERY);
        $promotionDiscount->setValue(10.0);
        $promotionDiscount->setConsiderAdvancedRules(false);
        $promotionDiscount->setPromotionDiscountPrices(new PromotionDiscountPriceCollection([$advancedPrice]));

        // simulate a recalculation where the copied delivery discount line item
        // carries the currency specific payload value and a QuantityPriceDefinition
        $discount = (new PromotionItemBuilder())
            ->buildDiscountLineItem('code-1', $promotion, $promotionDiscount, $currencyId, 2.0)
            ->setPriceDefinition(new QuantityPriceDefinition(0, new TaxRuleCollection(), 1));

        static::assertSame('4', $discount->getPayloadValue('value'));

        $delivery = new Delivery(
            new DeliveryPositionCollection(),
            new DeliveryDate(new \DateTimeImmutable(), new \DateTimeImmutable()),
            new ShippingMethodEntity(),
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(5.0, 5.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER
        );

        $cart = new Cart('promotion-test');
        $cart->setDeliveries(new DeliveryCollection([$delivery]));

        $this->promotionDeliveryCalculator->calculate(
            new LineItemCollection([$discount]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class)
        );

        $priceDefinition = $discount->getPriceDefinition();
        static::assertInstanceOf(AbsolutePriceDefinition::class, $priceDefinition);
        static::assertSame(4.0, $priceDefinition->getPrice());
        static::assertSame(4.0, $cart->getShippingCosts()->getTotalPrice());
    }

    public function testPromotionPrioritySorting(): void
    {
        $lineItems = new LineItem($this->ids->get('line-item-1'), LineItem::PRODUCT_LINE_ITEM_TYPE);
        $lineItems->setPriceDefinition(new AbsolutePriceDefinition(50.0));
        $lineItems->setLabel('Product');

        $firstDiscountItem = $this->getDiscountItem('first-promotion')
            ->setPayloadValue('code', 'code-1')
            ->setPayloadValue('exclusions', ['second-promotion'])
            ->setPayloadValue('priority', 1);

        $secondDiscountItem = $this->getDiscountItem('second-promotion')
            ->setPayloadValue('code', 'code-2')
            ->setPayloadValue('exclusions', ['first-promotion'])
            ->setPayloadValue('priority', 2)
            ->setPriceDefinition(new AbsolutePriceDefinition(-20.0));

        $delivery = new Delivery(
            new DeliveryPositionCollection(),
            new DeliveryDate(new \DateTimeImmutable(), new \DateTimeImmutable()),
            new ShippingMethodEntity(),
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(1.0, 1.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER
        );

        $cart = new Cart('promotion-test');
        $cart->addLineItems(new LineItemCollection([$lineItems]));
        $cart->setDeliveries(new DeliveryCollection([$delivery]));

        $this->promotionDeliveryCalculator->calculate(
            new LineItemCollection([$secondDiscountItem, $firstDiscountItem]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class)
        );

        static::assertCount(2, $cart->getLineItems());
        static::assertCount(2, $cart->getErrors());
        static::assertTrue($cart->getErrors()->has('promotion-discount-added-second-promotion-discount'));
        static::assertTrue($cart->getErrors()->has('promotion-not-eligible-first-promotion'));
    }

    /**
     * A valid delivery promotion keeps its exclusions even when its own discount does not reduce shipping costs.
     */
    public function testValidDeliveryPromotionWithZeroDiscountExcludesLowerPriorityPromotion(): void
    {
        $this->quantityPriceCalculator
            ->method('calculate')
            ->willReturnCallback(static function (QuantityPriceDefinition $definition): CalculatedPrice {
                return new CalculatedPrice($definition->getPrice(), $definition->getPrice(), new CalculatedTaxCollection(), new TaxRuleCollection());
            });

        $zeroDiscountItem = $this->getDiscountItem('zero-discount-promotion')
            ->setPayloadValue('code', 'code-1')
            ->setPayloadValue('exclusions', ['excluded-promotion'])
            ->setPayloadValue('priority', 2)
            ->setPriceDefinition(new AbsolutePriceDefinition(0));
        $excludedDiscountItem = $this->getDiscountItem('excluded-promotion')
            ->setPayloadValue('code', 'code-2')
            ->setPayloadValue('priority', 1);

        $delivery = new Delivery(
            new DeliveryPositionCollection(),
            new DeliveryDate(new \DateTimeImmutable(), new \DateTimeImmutable()),
            new ShippingMethodEntity(),
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(100.0, 100.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER
        );

        $cart = new Cart('promotion-test');
        $cart->setDeliveries(new DeliveryCollection([$delivery]));

        $this->promotionDeliveryCalculator->calculate(
            new LineItemCollection([$excludedDiscountItem, $zeroDiscountItem]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class)
        );

        static::assertSame(100.0, $cart->getShippingCosts()->getTotalPrice());
        static::assertTrue($cart->getErrors()->has('promotion-not-eligible-excluded-promotion'));
    }

    /**
     * preventCombination is resolved by the delivery calculator itself, e.g. when the cart calculator skipped a zero-value cart.
     */
    public function testPreventCombinationIsResolvedWithoutCartCalculator(): void
    {
        $this->quantityPriceCalculator
            ->method('calculate')
            ->willReturnCallback(static function (QuantityPriceDefinition $definition): CalculatedPrice {
                return new CalculatedPrice($definition->getPrice(), $definition->getPrice(), new CalculatedTaxCollection(), new TaxRuleCollection());
            });

        $preventCombinationDiscountItem = $this->getDiscountItem('prevent-combination-promotion')
            ->setPayloadValue('code', 'code-1')
            ->setPayloadValue('preventCombination', true)
            ->setPayloadValue('priority', 2);
        $otherDiscountItem = $this->getDiscountItem('other-promotion')
            ->setPayloadValue('code', 'code-2')
            ->setPayloadValue('priority', 1)
            ->setPriceDefinition(new AbsolutePriceDefinition(-20.0));

        $delivery = new Delivery(
            new DeliveryPositionCollection(),
            new DeliveryDate(new \DateTimeImmutable(), new \DateTimeImmutable()),
            new ShippingMethodEntity(),
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(100.0, 100.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER
        );

        $cart = new Cart('promotion-test');
        $cart->setDeliveries(new DeliveryCollection([$delivery]));

        $this->promotionDeliveryCalculator->calculate(
            new LineItemCollection([$otherDiscountItem, $preventCombinationDiscountItem]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class)
        );

        static::assertSame(90.0, $cart->getShippingCosts()->getTotalPrice());
        static::assertTrue($cart->getErrors()->has('promotion-not-eligible-other-promotion'));
    }

    /**
     * Test that fixed delivery discounts don't bypass exclusion checks
     * This test reproduces the bug where a fixed delivery discount is applied
     * even when excluded by a higher priority cart discount
     */
    public function testFixedDeliveryDiscountRespectsExclusion(): void
    {
        $this->quantityPriceCalculator
            ->method('calculate')
            ->willReturnCallback(static function (QuantityPriceDefinition $definition, SalesChannelContext $context): CalculatedPrice {
                return new CalculatedPrice($definition->getPrice(), $definition->getPrice(), new CalculatedTaxCollection(), new TaxRuleCollection());
            });

        // Prepare products to the cart
        $product1 = new LineItem($this->ids->get('product-1'), LineItem::PRODUCT_LINE_ITEM_TYPE);
        $product1->setPriceDefinition(new AbsolutePriceDefinition(150.0));
        $product1->setLabel('Product 1');
        $product1->setPrice(new CalculatedPrice(150.0, 150.0, new CalculatedTaxCollection(), new TaxRuleCollection()));

        // Higher priority cart discount that excludes the delivery discount
        $cartDiscount = new LineItem(self::CART_PROMOTION, PromotionProcessor::LINE_ITEM_TYPE);
        $cartDiscount->setPayloadValue('discountScope', PromotionDiscountEntity::SCOPE_CART);
        $cartDiscount->setPayloadValue('discountType', PromotionDiscountEntity::TYPE_ABSOLUTE);
        $cartDiscount->setPayloadValue('exclusions', [self::DELIVERY_PROMOTION]);
        $cartDiscount->setPayloadValue('promotionId', self::CART_PROMOTION);
        $cartDiscount->setPayloadValue('priority', 10); // Higher priority
        $cartDiscount->setPayloadValue('code', 'CART50');
        $cartDiscount->setReferencedId(self::CART_PROMOTION);
        $cartDiscount->setLabel('Cart Discount');

        // Lower priority delivery discount with TYPE_FIXED_UNIT that should be excluded
        $deliveryDiscount = $this->getDiscountItem(self::DELIVERY_PROMOTION)
            ->setPayloadValue('code', 'FREESHIP')
            ->setPayloadValue('exclusions', [self::CART_PROMOTION])
            ->setPayloadValue('discountType', PromotionDiscountEntity::TYPE_FIXED_UNIT)
            ->setPayloadValue('value', 0) // Free shipping
            ->setPayloadValue('priority', 1) // Lower priority
            ->setPriceDefinition(new AbsolutePriceDefinition(0));

        $delivery = new Delivery(
            new DeliveryPositionCollection(),
            new DeliveryDate(new \DateTimeImmutable(), new \DateTimeImmutable()),
            new ShippingMethodEntity(),
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(100.0, 100.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER
        );

        $cart = new Cart('promotion-test');
        $cart->setDeliveries(new DeliveryCollection([$delivery]));

        // Add product to cart
        $cart->addLineItems(new LineItemCollection([$product1]));

        // Add cart promotion
        $cart->addLineItems(new LineItemCollection([$cartDiscount]));

        // Calculate delivery promotions - the delivery discount should be excluded
        $this->promotionDeliveryCalculator->calculate(
            new LineItemCollection([$cartDiscount, $deliveryDiscount]),
            $cart,
            $cart,
            Generator::generateSalesChannelContext(),
        );

        // The delivery discount should NOT be applied due to exclusion
        static::assertSame(100.0, $cart->getShippingCosts()->getTotalPrice(), 'Shipping should still be 100 (not free) due to exclusion');

        // Check for promotion not eligible error
        static::assertTrue($cart->getErrors()->has('promotion-not-eligible-' . self::DELIVERY_PROMOTION), 'Delivery promotion should be marked as not eligible due to exclusion');
    }

    /**
     * Test that when multiple fixed delivery discounts exist without exclusions,
     * only the lowest one is applied (existing behavior should be preserved)
     */
    public function testMultipleFixedDeliveryDiscountsSelectsLowest(): void
    {
        $this->quantityPriceCalculator
            ->method('calculate')
            ->willReturnCallback(static function (QuantityPriceDefinition $definition, SalesChannelContext $context): CalculatedPrice {
                return new CalculatedPrice($definition->getPrice(), $definition->getPrice(), new CalculatedTaxCollection(), new TaxRuleCollection());
            });

        // First fixed delivery discount - sets shipping to 50
        $firstFixedDiscount = $this->getDiscountItem('first-fixed')
            ->setPayloadValue('code', 'SHIP50')
            ->setPayloadValue('discountType', PromotionDiscountEntity::TYPE_FIXED_UNIT)
            ->setPayloadValue('value', 50)
            ->setPayloadValue('priority', 1)
            ->setPriceDefinition(new AbsolutePriceDefinition(50));

        // Second fixed delivery discount - sets shipping to 20 (lower, should be selected)
        $secondFixedDiscount = $this->getDiscountItem('second-fixed')
            ->setPayloadValue('code', 'SHIP20')
            ->setPayloadValue('discountType', PromotionDiscountEntity::TYPE_FIXED_UNIT)
            ->setPayloadValue('value', 20)
            ->setPayloadValue('priority', 2)
            ->setPriceDefinition(new AbsolutePriceDefinition(20));

        // Third fixed delivery discount - sets shipping to 30
        $thirdFixedDiscount = $this->getDiscountItem('third-fixed')
            ->setPayloadValue('code', 'SHIP30')
            ->setPayloadValue('discountType', PromotionDiscountEntity::TYPE_FIXED_UNIT)
            ->setPayloadValue('value', 30)
            ->setPayloadValue('priority', 3)
            ->setPriceDefinition(new AbsolutePriceDefinition(30));

        $delivery = new Delivery(
            new DeliveryPositionCollection(),
            new DeliveryDate(new \DateTimeImmutable(), new \DateTimeImmutable()),
            new ShippingMethodEntity(),
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(100.0, 100.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER
        );

        // Prepare products to the cart
        $product1 = new LineItem($this->ids->get('product-1'), LineItem::PRODUCT_LINE_ITEM_TYPE);
        $product1->setPriceDefinition(new AbsolutePriceDefinition(150.0));
        $product1->setLabel('Product 1');
        $product1->setPrice(new CalculatedPrice(150.0, 150.0, new CalculatedTaxCollection(), new TaxRuleCollection()));

        $cart = new Cart('promotion-test');
        $cart->addLineItems(new LineItemCollection([$product1]));
        $cart->setDeliveries(new DeliveryCollection([$delivery]));

        // Calculate with all three fixed discounts
        $this->promotionDeliveryCalculator->calculate(
            new LineItemCollection([$firstFixedDiscount, $secondFixedDiscount, $thirdFixedDiscount]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class)
        );

        // Should apply the lowest fixed price (20)
        static::assertSame(20.0, $cart->getShippingCosts()->getTotalPrice(), 'Should set shipping to lowest fixed price of 20');
    }

    public function testFixedDeliveryDiscountsWithTheSamePriceKeepTheirOrder(): void
    {
        $this->quantityPriceCalculator
            ->method('calculate')
            ->willReturnCallback(static fn (QuantityPriceDefinition $definition): CalculatedPrice => new CalculatedPrice($definition->getPrice(), $definition->getPrice(), new CalculatedTaxCollection(), new TaxRuleCollection()));

        $first = $this->getDiscountItem('first-fixed')
            ->setPayloadValue('code', 'FIRST')
            ->setPayloadValue('discountType', PromotionDiscountEntity::TYPE_FIXED_UNIT)
            ->setPayloadValue('value', 20)
            ->setPriceDefinition(new AbsolutePriceDefinition(20));
        $second = $this->getDiscountItem('second-fixed')
            ->setPayloadValue('code', 'SECOND')
            ->setPayloadValue('discountType', PromotionDiscountEntity::TYPE_FIXED_UNIT)
            ->setPayloadValue('value', 20)
            ->setPriceDefinition(new AbsolutePriceDefinition(20));

        $cart = new Cart('promotion-test');
        $cart->setDeliveries(new DeliveryCollection([$this->createDelivery('warehouse', 100.0)]));

        $this->promotionDeliveryCalculator->calculate(
            new LineItemCollection([$first, $second]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class)
        );

        static::assertSame(
            ['warehouse', 'warehouse-first-fixed-discount'],
            array_values($cart->getDeliveries()->map(static fn (Delivery $delivery): ?string => $delivery->getIdentifier()))
        );
        static::assertSame(20.0, $cart->getShippingCosts()->getTotalPrice());
    }

    public function testNotApplicableFixedDeliveryDiscountDoesNotSuppressApplicableOne(): void
    {
        $this->quantityPriceCalculator
            ->method('calculate')
            ->willReturnCallback(static function (QuantityPriceDefinition $definition, SalesChannelContext $context): CalculatedPrice {
                return new CalculatedPrice($definition->getPrice(), $definition->getPrice(), new CalculatedTaxCollection(), new TaxRuleCollection());
            });

        $applicableDiscount = $this->getDiscountItem('applicable-fixed')
            ->setPayloadValue('code', 'SHIP50')
            ->setPayloadValue('discountType', PromotionDiscountEntity::TYPE_FIXED_UNIT)
            ->setPayloadValue('value', 50)
            ->setPayloadValue('priority', 1)
            ->setPriceDefinition(new AbsolutePriceDefinition(50));

        // cheaper, so it wins the reduction, but its requirement does not match the current cart
        $notApplicableDiscount = $this->getDiscountItem('not-applicable-fixed')
            ->setPayloadValue('code', 'SHIP20')
            ->setPayloadValue('discountType', PromotionDiscountEntity::TYPE_FIXED_UNIT)
            ->setPayloadValue('value', 20)
            ->setPayloadValue('priority', 2)
            ->setPriceDefinition(new AbsolutePriceDefinition(20));
        $notApplicableDiscount->setRequirement(new FalseRule());

        $delivery = new Delivery(
            new DeliveryPositionCollection(),
            new DeliveryDate(new \DateTimeImmutable(), new \DateTimeImmutable()),
            new ShippingMethodEntity(),
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(100.0, 100.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER
        );

        $cart = new Cart('promotion-test');
        $cart->setDeliveries(new DeliveryCollection([$delivery]));

        $this->promotionDeliveryCalculator->calculate(
            new LineItemCollection([$applicableDiscount, $notApplicableDiscount]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class)
        );

        static::assertSame(50.0, $cart->getShippingCosts()->getTotalPrice());
    }

    public function testNotApplicableFixedDeliveryDiscountWithEqualPriceAndHigherPriorityDoesNotSuppressApplicableOne(): void
    {
        $this->quantityPriceCalculator
            ->method('calculate')
            ->willReturnCallback(static function (QuantityPriceDefinition $definition, SalesChannelContext $context): CalculatedPrice {
                return new CalculatedPrice($definition->getPrice(), $definition->getPrice(), new CalculatedTaxCollection(), new TaxRuleCollection());
            });

        $applicableDiscount = $this->getDiscountItem('applicable-fixed')
            ->setPayloadValue('code', 'SHIP40')
            ->setPayloadValue('discountType', PromotionDiscountEntity::TYPE_FIXED_UNIT)
            ->setPayloadValue('value', 40)
            ->setPayloadValue('priority', 1)
            ->setPriceDefinition(new AbsolutePriceDefinition(40));

        // same fixed price, so the higher priority decides the order and this one ranks first
        $notApplicableDiscount = $this->getDiscountItem('not-applicable-fixed')
            ->setPayloadValue('code', 'SHIP40-B')
            ->setPayloadValue('discountType', PromotionDiscountEntity::TYPE_FIXED_UNIT)
            ->setPayloadValue('value', 40)
            ->setPayloadValue('priority', 99)
            ->setPriceDefinition(new AbsolutePriceDefinition(40));
        $notApplicableDiscount->setRequirement(new FalseRule());

        $delivery = new Delivery(
            new DeliveryPositionCollection(),
            new DeliveryDate(new \DateTimeImmutable(), new \DateTimeImmutable()),
            new ShippingMethodEntity(),
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(100.0, 100.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER
        );

        $cart = new Cart('promotion-test');
        $cart->setDeliveries(new DeliveryCollection([$delivery]));

        $this->promotionDeliveryCalculator->calculate(
            new LineItemCollection([$applicableDiscount, $notApplicableDiscount]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class)
        );

        static::assertSame(40.0, $cart->getShippingCosts()->getTotalPrice());
    }

    public function testAllFixedDeliveryDiscountsNotApplicableKeepsNotEligibleError(): void
    {
        $notApplicableDiscount = $this->getDiscountItem('not-applicable-fixed')
            ->setPayloadValue('code', 'SHIP20')
            ->setPayloadValue('discountType', PromotionDiscountEntity::TYPE_FIXED_UNIT)
            ->setPayloadValue('value', 20)
            ->setPayloadValue('priority', 1)
            ->setPriceDefinition(new AbsolutePriceDefinition(20));
        $notApplicableDiscount->setRequirement(new FalseRule());

        $delivery = new Delivery(
            new DeliveryPositionCollection(),
            new DeliveryDate(new \DateTimeImmutable(), new \DateTimeImmutable()),
            new ShippingMethodEntity(),
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(100.0, 100.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER
        );

        $cart = new Cart('promotion-test');
        $cart->setDeliveries(new DeliveryCollection([$delivery]));

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn(null);

        $this->promotionDeliveryCalculator->calculate(
            new LineItemCollection([$notApplicableDiscount]),
            $cart,
            $cart,
            $context
        );

        static::assertSame(100.0, $cart->getShippingCosts()->getTotalPrice());
        static::assertCount(1, $cart->getErrors());
        static::assertInstanceOf(PromotionNotEligibleError::class, $cart->getErrors()->first());
    }

    public function testNotApplicableFixedDeliveryDiscountDoesNotSuppressPercentageOne(): void
    {
        $this->quantityPriceCalculator
            ->method('calculate')
            ->willReturnCallback(static function (QuantityPriceDefinition $definition, SalesChannelContext $context): CalculatedPrice {
                return new CalculatedPrice($definition->getPrice(), $definition->getPrice(), new CalculatedTaxCollection(), new TaxRuleCollection());
            });

        $this->percentagePriceCalculator
            ->method('calculate')
            ->willReturnCallback(static function (float $percentage, PriceCollection $prices, SalesChannelContext $context): CalculatedPrice {
                $price = $prices->getTotalPriceAmount() * ($percentage / 100);

                return new CalculatedPrice($price, $price, new CalculatedTaxCollection(), new TaxRuleCollection());
            });

        $percentageDiscount = $this->getDiscountItem('percentage-delivery')
            ->setPayloadValue('code', 'SHIP30')
            ->setPayloadValue('discountType', PromotionDiscountEntity::TYPE_PERCENTAGE)
            ->setPayloadValue('value', 30)
            ->setPayloadValue('priority', 1)
            ->setPriceDefinition(new PercentagePriceDefinition(30));

        // a fixed price discount reduces the collection to itself, even though it does not apply to this cart
        $notApplicableDiscount = $this->getDiscountItem('not-applicable-fixed')
            ->setPayloadValue('code', 'SHIP20')
            ->setPayloadValue('discountType', PromotionDiscountEntity::TYPE_FIXED_UNIT)
            ->setPayloadValue('value', 20)
            ->setPayloadValue('priority', 2)
            ->setPriceDefinition(new AbsolutePriceDefinition(20));
        $notApplicableDiscount->setRequirement(new FalseRule());

        $delivery = new Delivery(
            new DeliveryPositionCollection(),
            new DeliveryDate(new \DateTimeImmutable(), new \DateTimeImmutable()),
            new ShippingMethodEntity(),
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(100.0, 100.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER
        );

        $cart = new Cart('promotion-test');
        $cart->setDeliveries(new DeliveryCollection([$delivery]));

        $this->promotionDeliveryCalculator->calculate(
            new LineItemCollection([$percentageDiscount, $notApplicableDiscount]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class)
        );

        static::assertSame(70.0, $cart->getShippingCosts()->getTotalPrice());
    }

    public function testNotLoggedInAddsSpecificErrorForDeliveryDiscount(): void
    {
        $discountItem = $this->getDiscountItem('delivery-promotion')
            ->setPayloadValue('code', 'SHIP10')
            ->setPayloadValue('hasPersonaRestriction', true)
            ->setPayloadValue('conditionRuleIds', ['rule-id-1'])
            ->setRequirement(new FalseRule());

        $delivery = new Delivery(
            new DeliveryPositionCollection(),
            new DeliveryDate(new \DateTimeImmutable(), new \DateTimeImmutable()),
            new ShippingMethodEntity(),
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(40.0, 40.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER
        );

        $cart = new Cart('promotion-test');
        $cart->setDeliveries(new DeliveryCollection([$delivery]));

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn(null);

        $this->promotionDeliveryCalculator->calculate(
            new LineItemCollection([$discountItem]),
            $cart,
            $cart,
            $context
        );

        static::assertCount(1, $cart->getErrors());
        $error = $cart->getErrors()->first();
        static::assertInstanceOf(PromotionNotEligibleError::class, $error);
        static::assertSame('promotion-not-eligible-not-logged-in', $error->getMessageKey());
    }

    public function testGuestGetsGenericErrorWhenOnlyCartRuleFailsForDeliveryDiscount(): void
    {
        $discountItem = $this->getDiscountItem('delivery-promotion')
            ->setPayloadValue('code', 'SHIP10')
            ->setPayloadValue('hasPersonaRestriction', true)
            ->setPayloadValue('conditionRuleIds', ['rule-id-1'])
            ->setRequirement($this->getPreconditionRule(new TrueRule(), new FalseRule()));

        $delivery = new Delivery(
            new DeliveryPositionCollection(),
            new DeliveryDate(new \DateTimeImmutable(), new \DateTimeImmutable()),
            new ShippingMethodEntity(),
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(40.0, 40.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER
        );

        $cart = new Cart('promotion-test');
        $cart->setDeliveries(new DeliveryCollection([$delivery]));

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn(null);

        $this->promotionDeliveryCalculator->calculate(
            new LineItemCollection([$discountItem]),
            $cart,
            $cart,
            $context
        );

        static::assertCount(1, $cart->getErrors());
        $error = $cart->getErrors()->first();
        static::assertInstanceOf(PromotionNotEligibleError::class, $error);
        static::assertSame('promotion-not-eligible', $error->getMessageKey());
    }

    public function testGuestGetsNotLoggedInErrorWhenPersonaRuleFailsForDeliveryDiscount(): void
    {
        $discountItem = $this->getDiscountItem('delivery-promotion')
            ->setPayloadValue('code', 'SHIP10')
            ->setPayloadValue('hasPersonaRestriction', true)
            ->setPayloadValue('conditionRuleIds', ['rule-id-1'])
            ->setRequirement($this->getPreconditionRule(new FalseRule(), new TrueRule()));

        $delivery = new Delivery(
            new DeliveryPositionCollection(),
            new DeliveryDate(new \DateTimeImmutable(), new \DateTimeImmutable()),
            new ShippingMethodEntity(),
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(40.0, 40.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER
        );

        $cart = new Cart('promotion-test');
        $cart->setDeliveries(new DeliveryCollection([$delivery]));

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn(null);

        $this->promotionDeliveryCalculator->calculate(
            new LineItemCollection([$discountItem]),
            $cart,
            $cart,
            $context
        );

        static::assertCount(1, $cart->getErrors());
        $error = $cart->getErrors()->first();
        static::assertInstanceOf(PromotionNotEligibleError::class, $error);
        static::assertSame('promotion-not-eligible-not-logged-in', $error->getMessageKey());
    }

    public function testGuestGetsGenericErrorWhenPersonaCustomersAssignedWithoutRestrictionForDeliveryDiscount(): void
    {
        $discountItem = $this->getDiscountItem('delivery-promotion')
            ->setPayloadValue('code', 'SHIP10')
            ->setPayloadValue('hasPersonaRestriction', true)
            ->setPayloadValue('conditionRuleIds', ['rule-id-1'])
            ->setRequirement($this->getPreconditionRuleWithPersonaCustomers(new FalseRule()));

        $delivery = new Delivery(
            new DeliveryPositionCollection(),
            new DeliveryDate(new \DateTimeImmutable(), new \DateTimeImmutable()),
            new ShippingMethodEntity(),
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(40.0, 40.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER
        );

        $cart = new Cart('promotion-test');
        $cart->setDeliveries(new DeliveryCollection([$delivery]));

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn(null);

        $this->promotionDeliveryCalculator->calculate(
            new LineItemCollection([$discountItem]),
            $cart,
            $cart,
            $context
        );

        static::assertCount(1, $cart->getErrors());
        $error = $cart->getErrors()->first();
        static::assertInstanceOf(PromotionNotEligibleError::class, $error);
        static::assertSame('promotion-not-eligible', $error->getMessageKey());
    }

    public function testRuleIdsPassedForDeliveryDiscountError(): void
    {
        $discountItem = $this->getDiscountItem('delivery-promotion')
            ->setPayloadValue('code', 'SHIP10')
            ->setPayloadValue('hasPersonaRestriction', false)
            ->setPayloadValue('conditionRuleIds', ['rule-id-1', 'rule-id-2'])
            ->setRequirement(new FalseRule());

        $delivery = new Delivery(
            new DeliveryPositionCollection(),
            new DeliveryDate(new \DateTimeImmutable(), new \DateTimeImmutable()),
            new ShippingMethodEntity(),
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice(40.0, 40.0, new CalculatedTaxCollection(), new TaxRuleCollection()),
            Delivery::DEFAULT_IDENTIFIER
        );

        $cart = new Cart('promotion-test');
        $cart->setDeliveries(new DeliveryCollection([$delivery]));

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn(null);

        $this->promotionDeliveryCalculator->calculate(
            new LineItemCollection([$discountItem]),
            $cart,
            $cart,
            $context
        );

        static::assertCount(1, $cart->getErrors());
        $error = $cart->getErrors()->first();
        static::assertInstanceOf(PromotionNotEligibleError::class, $error);
        static::assertSame('promotion-not-eligible', $error->getMessageKey());
        static::assertSame(['rule-id-1', 'rule-id-2'], $error->getRuleIds());
    }

    public function testShippingDiscountDeliveriesAreNamedAfterTheDiscountedDeliveryAndTheDiscount(): void
    {
        $this->quantityPriceCalculator
            ->method('calculate')
            ->willReturnCallback(static fn (QuantityPriceDefinition $definition): CalculatedPrice => new CalculatedPrice($definition->getPrice(), $definition->getPrice(), new CalculatedTaxCollection(), new TaxRuleCollection()));

        $cart = new Cart('promotion-test');
        $cart->setDeliveries(new DeliveryCollection([
            $this->createDelivery('warehouse-1', 10.0),
            $this->createDelivery('warehouse-2', 10.0),
        ]));

        $spreadOverBothDeliveries = $this->getDiscountItem('promotion-a')
            ->setPayloadValue('code', 'code-a')
            ->setPriceDefinition(new AbsolutePriceDefinition(-15.0));
        $onTheFirstDelivery = $this->getDiscountItem('promotion-b')
            ->setPayloadValue('code', 'code-b')
            ->setPriceDefinition(new AbsolutePriceDefinition(-2.0));

        $this->promotionDeliveryCalculator->calculate(
            new LineItemCollection([$spreadOverBothDeliveries, $onTheFirstDelivery]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class)
        );

        static::assertSame(
            ['warehouse-1', 'warehouse-2', 'warehouse-1-promotion-a-discount', 'warehouse-2-promotion-a-discount', 'warehouse-1-promotion-b-discount'],
            array_values($cart->getDeliveries()->map(static fn (Delivery $delivery): ?string => $delivery->getIdentifier()))
        );
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testShippingDiscountDeliveryOfADeliveryWithoutIdentifierHasNone(): void
    {
        $this->quantityPriceCalculator
            ->method('calculate')
            ->willReturnCallback(static fn (QuantityPriceDefinition $definition): CalculatedPrice => new CalculatedPrice($definition->getPrice(), $definition->getPrice(), new CalculatedTaxCollection(), new TaxRuleCollection()));

        $cart = new Cart('promotion-test');
        $cart->setDeliveries(new DeliveryCollection([$this->createDelivery(null, 10.0)]));

        $this->promotionDeliveryCalculator->calculate(
            new LineItemCollection([$this->getDiscountItem('discount-a')->setPayloadValue('code', 'code-a')]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class)
        );

        static::assertCount(2, $cart->getDeliveries());
        static::assertNull($cart->getDeliveries()->last()?->getIdentifier());
    }

    private function createDelivery(?string $identifier, float $shippingCosts): Delivery
    {
        return new Delivery(
            new DeliveryPositionCollection(),
            new DeliveryDate(new \DateTimeImmutable(), new \DateTimeImmutable()),
            new ShippingMethodEntity(),
            new ShippingLocation(new CountryEntity(), null, null),
            new CalculatedPrice($shippingCosts, $shippingCosts, new CalculatedTaxCollection(), new TaxRuleCollection()),
            $identifier
        );
    }

    private function getPreconditionRule(Rule $personaRule, Rule $cartRule): Rule
    {
        $promotion = new PromotionEntity();
        $promotion->setPersonaRules(new RuleCollection([$this->getRuleEntity($personaRule)]));
        $promotion->setCartRules(new RuleCollection([$this->getRuleEntity($cartRule)]));

        return $promotion->getPreconditionRule();
    }

    private function getPreconditionRuleWithPersonaCustomers(Rule $cartRule): Rule
    {
        $customer = new CustomerEntity();
        $customer->setUniqueIdentifier(Uuid::randomHex());
        $customer->setCustomerNumber('1000');

        $promotion = new PromotionEntity();
        $promotion->setCustomerRestriction(false);
        $promotion->setPersonaCustomers(new CustomerCollection([$customer]));
        $promotion->setCartRules(new RuleCollection([$this->getRuleEntity($cartRule)]));

        return $promotion->getPreconditionRule();
    }

    private function getRuleEntity(Rule $rule): RuleEntity
    {
        $ruleEntity = new RuleEntity();
        $ruleEntity->setUniqueIdentifier(Uuid::randomHex());
        $ruleEntity->setPayload($rule);

        return $ruleEntity;
    }

    private function getDiscountItem(string $promotionId = 'promotion', ?string $discountId = null): LineItem
    {
        if ($discountId === null) {
            $discountId = $promotionId . '-discount';
        }

        $discountItemToBeExcluded = new LineItem($discountId, PromotionProcessor::LINE_ITEM_TYPE);
        $discountItemToBeExcluded->setRequirement(null);
        $discountItemToBeExcluded->setPayloadValue('discountScope', PromotionDiscountEntity::SCOPE_DELIVERY);
        $discountItemToBeExcluded->setPayloadValue('discountType', PromotionDiscountEntity::TYPE_ABSOLUTE);
        $discountItemToBeExcluded->setPayloadValue('exclusions', []);
        $discountItemToBeExcluded->setPayloadValue('promotionId', $promotionId);
        $discountItemToBeExcluded->setReferencedId($promotionId);
        $discountItemToBeExcluded->setLabel($promotionId);
        $discountItemToBeExcluded->setPriceDefinition(new AbsolutePriceDefinition(-10.0));

        return $discountItemToBeExcluded;
    }
}
