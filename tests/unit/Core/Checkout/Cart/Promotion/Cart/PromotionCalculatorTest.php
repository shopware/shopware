<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Cart\Promotion\Cart;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\LineItem\Group\LineItemGroupBuilder;
use Shopware\Core\Checkout\Cart\LineItem\Group\LineItemQuantity;
use Shopware\Core\Checkout\Cart\LineItem\Group\LineItemQuantityCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItemQuantitySplitter;
use Shopware\Core\Checkout\Cart\Price\AbsolutePriceCalculator;
use Shopware\Core\Checkout\Cart\Price\AmountCalculator;
use Shopware\Core\Checkout\Cart\Price\PercentagePriceCalculator;
use Shopware\Core\Checkout\Cart\Price\Struct\AbsolutePriceDefinition;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Rule\LineItemRule;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Promotion\Aggregate\PromotionDiscount\PromotionDiscountEntity;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Composition\DiscountCompositionBuilder;
use Shopware\Core\Checkout\Promotion\Cart\Discount\DiscountLineItem;
use Shopware\Core\Checkout\Promotion\Cart\Discount\DiscountPackage;
use Shopware\Core\Checkout\Promotion\Cart\Discount\DiscountPackageCollection;
use Shopware\Core\Checkout\Promotion\Cart\Discount\DiscountPackager;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Filter\AdvancedPackagePicker;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Filter\PackageFilter;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Filter\SetGroupScopeFilter;
use Shopware\Core\Checkout\Promotion\Cart\Error\PromotionExcludedError;
use Shopware\Core\Checkout\Promotion\Cart\Error\PromotionNotEligibleError;
use Shopware\Core\Checkout\Promotion\Cart\PromotionCalculator;
use Shopware\Core\Checkout\Promotion\Cart\PromotionProcessor;
use Shopware\Core\Checkout\Promotion\PromotionEntity;
use Shopware\Core\Checkout\Promotion\PromotionException;
use Shopware\Core\Checkout\Promotion\Rule\PromotionLineItemRule;
use Shopware\Core\Content\Rule\RuleCollection;
use Shopware\Core\Content\Rule\RuleEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Rule;
use Shopware\Core\Framework\Util\HtmlSanitizer;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\Stub\Rule\FalseRule;
use Shopware\Core\Test\Stub\Rule\TrueRule;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PromotionCalculator::class)]
class PromotionCalculatorTest extends TestCase
{
    private IdsCollection $ids;

    private PromotionCalculator $promotionCalculator;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();

        $this->promotionCalculator = new PromotionCalculator(
            static::createStub(AmountCalculator::class),
            static::createStub(AbsolutePriceCalculator::class),
            static::createStub(LineItemGroupBuilder::class),
            static::createStub(DiscountCompositionBuilder::class),
            static::createStub(PackageFilter::class),
            static::createStub(AdvancedPackagePicker::class),
            static::createStub(SetGroupScopeFilter::class),
            static::createStub(LineItemQuantitySplitter::class),
            static::createStub(PercentagePriceCalculator::class),
            static::createStub(DiscountPackager::class),
            static::createStub(DiscountPackager::class),
            static::createStub(DiscountPackager::class),
            static::createStub(HtmlSanitizer::class)
        );
    }

    public function testThrowsExceptionWhenInvalidScopeDefinition(): void
    {
        $this->expectExceptionObject(PromotionException::invalidScopeDefinition('invalid-scope'));

        $lineItems = new LineItem($this->ids->get('line-item-1'), LineItem::PRODUCT_LINE_ITEM_TYPE);
        $lineItems->setPriceDefinition(new AbsolutePriceDefinition(50.0));
        $lineItems->setLabel('Product');

        $discountItem = $this->getDiscountItem('first-promotion')
            ->setPayloadValue('code', 'code-1')
            ->setPayloadValue('exclusions', ['second-promotion'])
            ->setPayloadValue('priority', 2)
            ->setPayloadValue('discountScope', 'invalid-scope');

        $cart = new Cart('promotion-test');
        $cart->addLineItems(new LineItemCollection([$lineItems]));

        $this->promotionCalculator->calculate(
            new LineItemCollection([$discountItem]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class),
            new CartBehavior()
        );
    }

    public function testPromotionPrioritySorting(): void
    {
        $lineItems = new LineItem($this->ids->get('line-item-1'), LineItem::PRODUCT_LINE_ITEM_TYPE);
        $lineItems->setPriceDefinition(new AbsolutePriceDefinition(50.0));
        $lineItems->setLabel('Product');

        $firstDiscountItem = $this->getDiscountItem('first-promotion')
            ->setPayloadValue('code', 'code-1')
            ->setPayloadValue('exclusions', ['second-promotion'])
            ->setPayloadValue('priority', 2);

        $secondDiscountItem = $this->getDiscountItem('second-promotion')
            ->setPayloadValue('code', 'code-2')
            ->setPayloadValue('exclusions', ['first-promotion'])
            ->setPayloadValue('priority', 1)
            ->setPriceDefinition(new AbsolutePriceDefinition(-20.0));

        $cart = new Cart('promotion-test');
        $cart->addLineItems(new LineItemCollection([$lineItems]));

        $this->promotionCalculator->calculate(
            new LineItemCollection([$secondDiscountItem, $firstDiscountItem]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class),
            new CartBehavior()
        );

        static::assertCount(1, $cart->getErrors());
        $error = $cart->getErrors()->first();

        static::assertInstanceOf(PromotionExcludedError::class, $error);
        static::assertSame('Promotion second-promotion-discount was excluded for cart.', $error->getMessage());
    }

    /**
     * Same-priority promotions are processed in loading order to avoid mutually excluding each other.
     */
    public function testSamePriorityExclusionsRespectLoadingOrder(): void
    {
        $this->promotionCalculator = $this->getCalculatorWithProductPackage();
        $firstDiscountItem = $this->getDiscountItem('first-promotion')
            ->setPayloadValue('code', 'code-1')
            ->setPayloadValue('exclusions', ['second-promotion']);
        $secondDiscountItem = $this->getDiscountItem('second-promotion')
            ->setPayloadValue('code', 'code-2')
            ->setPayloadValue('exclusions', ['first-promotion']);

        $cart = $this->getCartWithProduct();

        $this->promotionCalculator->calculate(
            new LineItemCollection([$firstDiscountItem, $secondDiscountItem]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class),
            new CartBehavior()
        );

        static::assertCount(1, $cart->getErrors());
        static::assertInstanceOf(PromotionExcludedError::class, $cart->getErrors()->first());
        static::assertSame($firstDiscountItem, $cart->getLineItems()->get($firstDiscountItem->getId()));
        static::assertNull($cart->getLineItems()->get($secondDiscountItem->getId()));
    }

    /**
     * A higher-priority promotion configured to prevent combinations excludes every other promotion.
     */
    public function testHigherPriorityPreventCombinationExcludesOtherPromotion(): void
    {
        $this->promotionCalculator = $this->getCalculatorWithProductPackage();
        $preventCombinationDiscountItem = $this->getDiscountItem('prevent-combination-promotion')
            ->setPayloadValue('code', 'code-1')
            ->setPayloadValue('preventCombination', true)
            ->setPayloadValue('priority', 2);
        $otherDiscountItem = $this->getDiscountItem('other-promotion')
            ->setPayloadValue('code', 'code-2')
            ->setPayloadValue('priority', 1);

        $cart = $this->getCartWithProduct();

        $this->promotionCalculator->calculate(
            new LineItemCollection([$otherDiscountItem, $preventCombinationDiscountItem]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class),
            new CartBehavior()
        );

        static::assertInstanceOf(PromotionExcludedError::class, $cart->getErrors()->first());
        static::assertSame($preventCombinationDiscountItem, $cart->getLineItems()->get($preventCombinationDiscountItem->getId()));
        static::assertNull($cart->getLineItems()->get($otherDiscountItem->getId()));
    }

    /**
     * Reverse exclusions ensure a lower-priority prevent-combination promotion cannot override a higher-priority one.
     */
    public function testLowerPriorityPreventCombinationIsExcludedByHigherPriorityPromotion(): void
    {
        $this->promotionCalculator = $this->getCalculatorWithProductPackage();
        $higherPriorityDiscountItem = $this->getDiscountItem('higher-priority-promotion')
            ->setPayloadValue('code', 'code-1')
            ->setPayloadValue('priority', 2);
        $preventCombinationDiscountItem = $this->getDiscountItem('prevent-combination-promotion')
            ->setPayloadValue('code', 'code-2')
            ->setPayloadValue('preventCombination', true)
            ->setPayloadValue('priority', 1);

        $cart = $this->getCartWithProduct();

        $this->promotionCalculator->calculate(
            new LineItemCollection([$preventCombinationDiscountItem, $higherPriorityDiscountItem]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class),
            new CartBehavior()
        );

        static::assertInstanceOf(PromotionExcludedError::class, $cart->getErrors()->first());
        static::assertSame($higherPriorityDiscountItem, $cart->getLineItems()->get($higherPriorityDiscountItem->getId()));
        static::assertNull($cart->getLineItems()->get($preventCombinationDiscountItem->getId()));
    }

    /**
     * A valid higher-priority delivery promotion can exclude a cart-scope promotion before delivery processing runs.
     */
    public function testHigherPriorityDeliveryPromotionExcludesCartPromotion(): void
    {
        $deliveryDiscountItem = $this->getDiscountItem('delivery-promotion')
            ->setPayloadValue('code', 'code-1')
            ->setPayloadValue('discountScope', PromotionDiscountEntity::SCOPE_DELIVERY)
            ->setPayloadValue('exclusions', ['cart-promotion'])
            ->setPayloadValue('priority', 2);
        $cartDiscountItem = $this->getDiscountItem('cart-promotion')
            ->setPayloadValue('code', 'code-2')
            ->setPayloadValue('priority', 1);

        $cart = new Cart('promotion-test');

        $this->promotionCalculator->calculate(
            new LineItemCollection([$cartDiscountItem, $deliveryDiscountItem]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class),
            new CartBehavior()
        );

        static::assertInstanceOf(PromotionExcludedError::class, $cart->getErrors()->first());
        static::assertNull($cart->getLineItems()->get($cartDiscountItem->getId()));
        static::assertCount(0, $cart->getLineItems()->filterType(PromotionProcessor::LINE_ITEM_TYPE));
    }

    /**
     * A promotion that failed its requirement check does not exclude later promotions, even when the cart changes so that it would pass now.
     */
    public function testPromotionFailingItsRequirementDoesNotExcludeLaterPromotions(): void
    {
        $this->promotionCalculator = $this->getCalculatorWithProductPackage();
        $dependentDiscountItem = $this->getDiscountItem('dependent-promotion')
            ->setPayloadValue('code', 'code-1')
            ->setPayloadValue('exclusions', ['other-promotion'])
            ->setPayloadValue('priority', 3)
            ->setRequirement(new PromotionLineItemRule(Rule::OPERATOR_EQ, ['applied-promotion']));
        $appliedDiscountItem = $this->getDiscountItem('applied-promotion')
            ->setPayloadValue('code', 'code-2')
            ->setPayloadValue('priority', 2);
        $otherDiscountItem = $this->getDiscountItem('other-promotion')
            ->setPayloadValue('code', 'code-3')
            ->setPayloadValue('priority', 1);

        $cart = $this->getCartWithProduct();

        $this->promotionCalculator->calculate(
            new LineItemCollection([$otherDiscountItem, $appliedDiscountItem, $dependentDiscountItem]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class),
            new CartBehavior()
        );

        static::assertTrue($cart->getErrors()->has('promotion-not-eligible-dependent-promotion'));
        static::assertFalse($cart->getErrors()->has('promotion-excluded'));
        static::assertNull($cart->getLineItems()->get($dependentDiscountItem->getId()));
        static::assertSame($appliedDiscountItem, $cart->getLineItems()->get($appliedDiscountItem->getId()));
    }

    /**
     * Resolving preventCombination must not write back into the payload, which is persisted for pinned and order promotions.
     */
    public function testPreventCombinationDoesNotRewriteExclusionsPayload(): void
    {
        $this->promotionCalculator = $this->getCalculatorWithProductPackage();
        $preventCombinationDiscountItem = $this->getDiscountItem('prevent-combination-promotion')
            ->setPayloadValue('code', 'code-1')
            ->setPayloadValue('preventCombination', true)
            ->setPayloadValue('priority', 2);
        $restoredDiscountItem = $this->getDiscountItem('restored-promotion')
            ->setPayloadValue('code', 'code-2')
            ->setPayloadValue('exclusions', ['removed-promotion'])
            ->setPayloadValue('priority', 1);

        $cart = $this->getCartWithProduct();

        $this->promotionCalculator->calculate(
            new LineItemCollection([$restoredDiscountItem, $preventCombinationDiscountItem]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class),
            new CartBehavior()
        );

        static::assertInstanceOf(PromotionExcludedError::class, $cart->getErrors()->first());
        static::assertNull($cart->getLineItems()->get($restoredDiscountItem->getId()));
        static::assertSame([], $preventCombinationDiscountItem->getPayloadValue('exclusions'));
        static::assertSame(['removed-promotion'], $restoredDiscountItem->getPayloadValue('exclusions'));
    }

    public function testPreventCombinationExcludesPromotionWithoutExclusionsPayload(): void
    {
        $this->promotionCalculator = $this->getCalculatorWithProductPackage();
        $preventCombinationDiscountItem = $this->getDiscountItem('prevent-combination-promotion')
            ->setPayloadValue('code', 'code-1')
            ->setPayloadValue('preventCombination', true)
            ->setPayloadValue('priority', 2);
        $legacyDiscountItem = $this->getDiscountItem('legacy-promotion')
            ->setPayloadValue('code', 'code-2')
            ->setPayloadValue('priority', 1);
        $legacyDiscountItem->removePayloadValue('exclusions');

        $cart = $this->getCartWithProduct();

        $this->promotionCalculator->calculate(
            new LineItemCollection([$legacyDiscountItem, $preventCombinationDiscountItem]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class),
            new CartBehavior()
        );

        static::assertInstanceOf(PromotionExcludedError::class, $cart->getErrors()->first());
        static::assertSame($preventCombinationDiscountItem, $cart->getLineItems()->get($preventCombinationDiscountItem->getId()));
        static::assertNull($cart->getLineItems()->get($legacyDiscountItem->getId()));
    }

    public function testAddDiscountWithPackages(): void
    {
        $lineItem1 = new LineItem($this->ids->get('line-item-1'), LineItem::PRODUCT_LINE_ITEM_TYPE, $this->ids->get('line-item-1'));
        $lineItem1->setPriceDefinition(new AbsolutePriceDefinition(50.0));
        $lineItem1->setLabel('Product 50 1');
        $lineItem1->setPrice(new CalculatedPrice(50.0, 50.0, new CalculatedTaxCollection(), new TaxRuleCollection()));

        $lineItem2 = new LineItem($this->ids->get('line-item-2'), LineItem::PRODUCT_LINE_ITEM_TYPE, $this->ids->get('line-item-2'), 10);
        $lineItem2->setPriceDefinition(new AbsolutePriceDefinition(100.0));
        $lineItem2->setLabel('Product 100 10');
        $lineItem2->setPrice(new CalculatedPrice(10.0, 100.0, new CalculatedTaxCollection(), new TaxRuleCollection(), 10));

        $discountPackage = new DiscountPackage(new LineItemQuantityCollection([new LineItemQuantity($this->ids->get('line-item-1'), 1), new LineItemQuantity($this->ids->get('line-item-2'), 10)]));
        $cartPackager = $this->createMock(DiscountPackager::class);
        $cartPackager
            ->expects($this->once())
            ->method('getMatchingItems')
            ->willReturn(new DiscountPackageCollection([$discountPackage]));

        $lineItemQuantitySplitter = static::createStub(LineItemQuantitySplitter::class);
        $lineItemQuantitySplitter
            ->method('split')
            ->willReturnCallback(static fn (LineItem $item): LineItem => $item);

        $packageFilter = static::createStub(PackageFilter::class);
        $packageFilter
            ->method('filterPackages')
            ->willReturnCallback(static fn (DiscountLineItem $discount, DiscountPackageCollection $packages): DiscountPackageCollection => $packages);

        $advancedPackagePicker = static::createStub(AdvancedPackagePicker::class);
        $advancedPackagePicker
            ->method('pickItems')
            ->willReturnCallback(static fn (DiscountLineItem $discount, DiscountPackageCollection $packages): DiscountPackageCollection => $packages);

        $setGroupScopeFilter = static::createStub(SetGroupScopeFilter::class);
        $setGroupScopeFilter
            ->method('filter')
            ->willReturnCallback(static fn (DiscountLineItem $discount, DiscountPackageCollection $packages, SalesChannelContext $context): DiscountPackageCollection => $packages);

        $absolutePriceCalculator = static::createStub(AbsolutePriceCalculator::class);
        $absolutePriceCalculator
            ->method('calculate')
            ->willReturnCallback(static function (float $price): CalculatedPrice {
                return new CalculatedPrice($price, $price, new CalculatedTaxCollection(), new TaxRuleCollection());
            });

        $calculator = new PromotionCalculator(
            static::createStub(AmountCalculator::class),
            $absolutePriceCalculator,
            static::createStub(LineItemGroupBuilder::class),
            static::createStub(DiscountCompositionBuilder::class),
            $packageFilter,
            $advancedPackagePicker,
            $setGroupScopeFilter,
            $lineItemQuantitySplitter,
            static::createStub(PercentagePriceCalculator::class),
            $cartPackager,
            static::createStub(DiscountPackager::class),
            static::createStub(DiscountPackager::class),
            static::createStub(HtmlSanitizer::class)
        );

        $salesChannelContext = static::createStub(SalesChannelContext::class);
        $cart = new Cart('promotion-test');
        $cart->addLineItems(new LineItemCollection([$lineItem1, $lineItem2]));
        $cart->setPrice(new CartPrice(150, 150, 150, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));

        $discountItem = $this->getDiscountItem()
            ->setType(PromotionDiscountEntity::TYPE_ABSOLUTE);
        $collection = new LineItemCollection([$discountItem]);

        $calculator->calculate($collection, $cart, $cart, $salesChannelContext, new CartBehavior());

        static::assertNotNull($cart->getLineItems()->get($discountItem->getId()));
        static::assertSame(-10.0, $discountItem->getPrice()?->getTotalPrice());
        static::assertTrue($discountItem->hasPayloadValue('composition'));
    }

    public function testEnrichPackagesDropsPackageWithMissingLineItemInSplitItems(): void
    {
        $presentId = $this->ids->get('present-product');
        $missingId = $this->ids->get('stale-product');

        $presentItem = new LineItem($presentId, LineItem::PRODUCT_LINE_ITEM_TYPE, $presentId);
        $presentItem->setPriceDefinition(new AbsolutePriceDefinition(30.0));
        $presentItem->setLabel('Present product');
        $presentItem->setPrice(new CalculatedPrice(30.0, 30.0, new CalculatedTaxCollection(), new TaxRuleCollection()));

        $packageWithStaleRef = new DiscountPackage(
            new LineItemQuantityCollection([
                new LineItemQuantity($presentId, 1),
                new LineItemQuantity($missingId, 1),
            ])
        );

        $cartPackager = static::createStub(DiscountPackager::class);
        $cartPackager
            ->method('getMatchingItems')
            ->willReturn(new DiscountPackageCollection([$packageWithStaleRef]));

        $lineItemQuantitySplitter = static::createStub(LineItemQuantitySplitter::class);
        $lineItemQuantitySplitter
            ->method('split')
            ->willReturnCallback(static fn (LineItem $item): LineItem => $item);

        $packageFilter = static::createStub(PackageFilter::class);
        $packageFilter
            ->method('filterPackages')
            ->willReturnCallback(static fn (DiscountLineItem $d, DiscountPackageCollection $p): DiscountPackageCollection => $p);

        $advancedPackagePicker = static::createStub(AdvancedPackagePicker::class);
        $advancedPackagePicker
            ->method('pickItems')
            ->willReturnCallback(static fn (DiscountLineItem $d, DiscountPackageCollection $p): DiscountPackageCollection => $p);

        $setGroupScopeFilter = static::createStub(SetGroupScopeFilter::class);
        $setGroupScopeFilter
            ->method('filter')
            ->willReturnCallback(static fn (DiscountLineItem $d, DiscountPackageCollection $p): DiscountPackageCollection => $p);

        $absolutePriceCalculator = static::createStub(AbsolutePriceCalculator::class);
        $absolutePriceCalculator
            ->method('calculate')
            ->willReturnCallback(static fn (float $price): CalculatedPrice => new CalculatedPrice($price, $price, new CalculatedTaxCollection(), new TaxRuleCollection()));

        $calculator = new PromotionCalculator(
            static::createStub(AmountCalculator::class),
            $absolutePriceCalculator,
            static::createStub(LineItemGroupBuilder::class),
            static::createStub(DiscountCompositionBuilder::class),
            $packageFilter,
            $advancedPackagePicker,
            $setGroupScopeFilter,
            $lineItemQuantitySplitter,
            static::createStub(PercentagePriceCalculator::class),
            $cartPackager,
            static::createStub(DiscountPackager::class),
            static::createStub(DiscountPackager::class),
            static::createStub(HtmlSanitizer::class)
        );

        $cart = new Cart('promotion-test');
        $cart->addLineItems(new LineItemCollection([$presentItem]));
        $cart->setPrice(new CartPrice(30, 30, 30, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));

        $discountItem = $this->getDiscountItem('promo-stale-ref')
            ->setType(PromotionDiscountEntity::TYPE_ABSOLUTE);

        $calculator->calculate(
            new LineItemCollection([$discountItem]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class),
            new CartBehavior()
        );

        static::assertNull($cart->getLineItems()->get($discountItem->getId()));
    }

    public function testNotLoggedInAddsSpecificError(): void
    {
        $discountItem = $this->getDiscountItem()
            ->setPayloadValue('code', 'PROMO10')
            ->setPayloadValue('hasPersonaRestriction', true)
            ->setPayloadValue('conditionRuleIds', ['rule-id-1'])
            ->setRequirement(new FalseRule());

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn(null);

        $cart = new Cart('promotion-test');

        $this->promotionCalculator->calculate(
            new LineItemCollection([$discountItem]),
            $cart,
            $cart,
            $context,
            new CartBehavior()
        );

        static::assertCount(1, $cart->getErrors());
        $error = $cart->getErrors()->first();
        static::assertInstanceOf(PromotionNotEligibleError::class, $error);
        static::assertSame('promotion-not-eligible-not-logged-in', $error->getMessageKey());
    }

    public function testGuestGetsGenericErrorWhenOnlyCartRuleFails(): void
    {
        $discountItem = $this->getDiscountItem()
            ->setPayloadValue('code', 'PROMO10')
            ->setPayloadValue('hasPersonaRestriction', true)
            ->setPayloadValue('conditionRuleIds', ['rule-id-1'])
            ->setRequirement($this->getPreconditionRule(new TrueRule(), new FalseRule()));

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn(null);

        $cart = new Cart('promotion-test');

        $this->promotionCalculator->calculate(
            new LineItemCollection([$discountItem]),
            $cart,
            $cart,
            $context,
            new CartBehavior()
        );

        static::assertCount(1, $cart->getErrors());
        $error = $cart->getErrors()->first();
        static::assertInstanceOf(PromotionNotEligibleError::class, $error);
        static::assertSame('promotion-not-eligible', $error->getMessageKey());
    }

    public function testGuestGetsNotLoggedInErrorWhenPersonaRuleFails(): void
    {
        $discountItem = $this->getDiscountItem()
            ->setPayloadValue('code', 'PROMO10')
            ->setPayloadValue('hasPersonaRestriction', true)
            ->setPayloadValue('conditionRuleIds', ['rule-id-1'])
            ->setRequirement($this->getPreconditionRule(new FalseRule(), new TrueRule()));

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn(null);

        $cart = new Cart('promotion-test');

        $this->promotionCalculator->calculate(
            new LineItemCollection([$discountItem]),
            $cart,
            $cart,
            $context,
            new CartBehavior()
        );

        static::assertCount(1, $cart->getErrors());
        $error = $cart->getErrors()->first();
        static::assertInstanceOf(PromotionNotEligibleError::class, $error);
        static::assertSame('promotion-not-eligible-not-logged-in', $error->getMessageKey());
    }

    public function testGuestGetsGenericErrorWhenPersonaCustomersAssignedWithoutRestriction(): void
    {
        $discountItem = $this->getDiscountItem()
            ->setPayloadValue('code', 'PROMO10')
            ->setPayloadValue('hasPersonaRestriction', true)
            ->setPayloadValue('conditionRuleIds', ['rule-id-1'])
            ->setRequirement($this->getPreconditionRuleWithPersonaCustomers(new FalseRule()));

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn(null);

        $cart = new Cart('promotion-test');

        $this->promotionCalculator->calculate(
            new LineItemCollection([$discountItem]),
            $cart,
            $cart,
            $context,
            new CartBehavior()
        );

        static::assertCount(1, $cart->getErrors());
        $error = $cart->getErrors()->first();
        static::assertInstanceOf(PromotionNotEligibleError::class, $error);
        static::assertSame('promotion-not-eligible', $error->getMessageKey());
    }

    public function testRuleIdsPassedToNotEligibleError(): void
    {
        $discountItem = $this->getDiscountItem()
            ->setPayloadValue('code', 'PROMO10')
            ->setPayloadValue('hasPersonaRestriction', false)
            ->setPayloadValue('conditionRuleIds', ['rule-id-1', 'rule-id-2'])
            ->setRequirement(new FalseRule());

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn(null);

        $cart = new Cart('promotion-test');

        $this->promotionCalculator->calculate(
            new LineItemCollection([$discountItem]),
            $cart,
            $cart,
            $context,
            new CartBehavior()
        );

        static::assertCount(1, $cart->getErrors());
        $error = $cart->getErrors()->first();
        static::assertInstanceOf(PromotionNotEligibleError::class, $error);
        static::assertSame('promotion-not-eligible', $error->getMessageKey());
        static::assertSame(['rule-id-1', 'rule-id-2'], $error->getRuleIds());
    }

    public function testLoggedInCustomerWithPersonaRestrictionUsesRuleIds(): void
    {
        $discountItem = $this->getDiscountItem()
            ->setPayloadValue('code', 'PROMO10')
            ->setPayloadValue('hasPersonaRestriction', true)
            ->setPayloadValue('conditionRuleIds', ['rule-id-persona'])
            ->setRequirement(new FalseRule());

        $context = static::createStub(SalesChannelContext::class);
        $context->method('getCustomer')->willReturn(new CustomerEntity());

        $cart = new Cart('promotion-test');

        $this->promotionCalculator->calculate(
            new LineItemCollection([$discountItem]),
            $cart,
            $cart,
            $context,
            new CartBehavior()
        );

        static::assertCount(1, $cart->getErrors());
        $error = $cart->getErrors()->first();
        static::assertInstanceOf(PromotionNotEligibleError::class, $error);
        static::assertSame('promotion-not-eligible', $error->getMessageKey());
        static::assertSame(['rule-id-persona'], $error->getRuleIds());
    }

    public function testSpecificProductsErrorWhenNoPackagesAndProductRestricted(): void
    {
        $cart = $this->getCartWithProduct();

        $this->getCalculatorWithoutPackages()->calculate(
            new LineItemCollection([$this->getProductRestrictedDiscountItem(new FalseRule())]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class),
            new CartBehavior()
        );

        static::assertCount(1, $cart->getErrors());
        $error = $cart->getErrors()->first();
        static::assertInstanceOf(PromotionNotEligibleError::class, $error);
        static::assertSame('promotion-not-eligible-promotion', $error->getId());
        static::assertSame('promotion-not-eligible-specific-products', $error->getMessageKey());
    }

    public function testNoSpecificProductsErrorWhenRestrictedProductIsInCart(): void
    {
        $cart = $this->getCartWithProduct();

        $this->getCalculatorWithoutPackages()->calculate(
            new LineItemCollection([$this->getProductRestrictedDiscountItem(new TrueRule())]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class),
            new CartBehavior()
        );

        static::assertCount(0, $cart->getErrors());
    }

    public function testNoSpecificProductsErrorWithoutDiscountableProducts(): void
    {
        $cart = new Cart('promotion-test');
        $cart->add(new LineItem($this->ids->get('bundle'), LineItem::CONTAINER_LINE_ITEM));
        $cart->setPrice(new CartPrice(100, 100, 100, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));

        $this->getCalculatorWithoutPackages()->calculate(
            new LineItemCollection([$this->getProductRestrictedDiscountItem(new FalseRule())]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class),
            new CartBehavior()
        );

        static::assertCount(0, $cart->getErrors());
    }

    public function testNoSpecificProductsErrorWhenAtLeastOneDiscountableProductIsInCart(): void
    {
        $cart = $this->getCartWithProduct($this->ids->get('product-1'));
        $packages = new DiscountPackageCollection([
            new DiscountPackage(new LineItemQuantityCollection([new LineItemQuantity($this->ids->get('line-item-1'), 1)])),
        ]);

        $calculator = $this->getCalculatorWithPackages(
            $packages,
            fn (DiscountLineItem $discount): DiscountPackageCollection => $this->discountFiltersProduct($discount, $this->ids->get('product-1'))
                ? $packages
                : new DiscountPackageCollection([])
        );

        $calculator->calculate(
            new LineItemCollection([
                $this->getProductRestrictedDiscountItem(new LineItemRule(Rule::OPERATOR_EQ, [$this->ids->get('product-1')]), $this->ids->get('promotion-1'), $this->ids->get('discount-1')),
                $this->getProductRestrictedDiscountItem(new LineItemRule(Rule::OPERATOR_EQ, [$this->ids->get('product-2')]), $this->ids->get('promotion-1'), $this->ids->get('discount-2')),
            ]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class),
            new CartBehavior()
        );

        static::assertCount(0, $cart->getErrors());
    }

    public function testMultipleSpecificProductsErrorsWithMultiplePromotionsAndAllProductsRestricted(): void
    {
        $cart = $this->getCartWithProduct($this->ids->get('product-1'));

        $this->getCalculatorWithoutPackages()->calculate(
            new LineItemCollection([
                $this->getProductRestrictedDiscountItem(new LineItemRule(Rule::OPERATOR_EQ, [$this->ids->get('product-2')]), $this->ids->get('promotion-1'), $this->ids->get('discount-1')),
                $this->getProductRestrictedDiscountItem(new LineItemRule(Rule::OPERATOR_EQ, [$this->ids->get('product-3')]), $this->ids->get('promotion-2'), $this->ids->get('discount-2')),
            ]),
            $cart,
            $cart,
            static::createStub(SalesChannelContext::class),
            new CartBehavior()
        );

        static::assertCount(2, $cart->getErrors());
        static::assertTrue($cart->getErrors()->has('promotion-not-eligible-' . $this->ids->get('promotion-1')));
        static::assertTrue($cart->getErrors()->has('promotion-not-eligible-' . $this->ids->get('promotion-2')));

        $error = $cart->getErrors()->get('promotion-not-eligible-' . $this->ids->get('promotion-1'));
        static::assertInstanceOf(PromotionNotEligibleError::class, $error);
        static::assertSame('promotion-not-eligible-' . $this->ids->get('promotion-1'), $error->getId());
        static::assertSame('promotion-not-eligible-specific-products', $error->getMessageKey());

        $error = $cart->getErrors()->get('promotion-not-eligible-' . $this->ids->get('promotion-2'));
        static::assertInstanceOf(PromotionNotEligibleError::class, $error);
        static::assertSame('promotion-not-eligible-' . $this->ids->get('promotion-2'), $error->getId());
        static::assertSame('promotion-not-eligible-specific-products', $error->getMessageKey());
    }

    private function getCalculatorWithProductPackage(): PromotionCalculator
    {
        return $this->getCalculatorWithPackages(new DiscountPackageCollection([
            new DiscountPackage(new LineItemQuantityCollection([new LineItemQuantity($this->ids->get('line-item-1'), 1)])),
        ]));
    }

    private function discountFiltersProduct(DiscountLineItem $discount, string $productId): bool
    {
        $definition = $discount->getPriceDefinition();
        $filter = $definition instanceof AbsolutePriceDefinition ? $definition->getFilter() : null;

        return $filter instanceof LineItemRule && $filter->getIdentifiers() === [$productId];
    }

    private function getCalculatorWithoutPackages(): PromotionCalculator
    {
        return $this->getCalculatorWithPackages(new DiscountPackageCollection([]));
    }

    private function getCalculatorWithPackages(DiscountPackageCollection $packages, ?\Closure $packagesByDiscount = null): PromotionCalculator
    {
        $cartPackager = static::createStub(DiscountPackager::class);
        if ($packagesByDiscount === null) {
            $cartPackager->method('getMatchingItems')->willReturn($packages);
        } else {
            $cartPackager->method('getMatchingItems')->willReturnCallback($packagesByDiscount);
        }

        $compositionBuilder = static::createStub(DiscountCompositionBuilder::class);
        $compositionBuilder->method('aggregateCompositionItems')->willReturnArgument(0);

        $splitter = static::createStub(LineItemQuantitySplitter::class);
        $splitter->method('split')->willReturnCallback(static fn (LineItem $item): LineItem => $item);
        $filter = static::createStub(PackageFilter::class);
        $filter->method('filterPackages')->willReturnCallback(static fn (DiscountLineItem $discount, DiscountPackageCollection $packages): DiscountPackageCollection => $packages);
        $picker = static::createStub(AdvancedPackagePicker::class);
        $picker->method('pickItems')->willReturnCallback(static fn (DiscountLineItem $discount, DiscountPackageCollection $packages): DiscountPackageCollection => $packages);
        $rules = static::createStub(SetGroupScopeFilter::class);
        $rules->method('filter')->willReturnCallback(static fn (DiscountLineItem $discount, DiscountPackageCollection $packages): DiscountPackageCollection => $packages);
        $priceCalculator = static::createStub(AbsolutePriceCalculator::class);
        $priceCalculator->method('calculate')->willReturnCallback(static fn (float $price): CalculatedPrice => new CalculatedPrice($price, $price, new CalculatedTaxCollection(), new TaxRuleCollection()));

        return new PromotionCalculator(
            static::createStub(AmountCalculator::class),
            $priceCalculator,
            static::createStub(LineItemGroupBuilder::class),
            $compositionBuilder,
            $filter,
            $picker,
            $rules,
            $splitter,
            static::createStub(PercentagePriceCalculator::class),
            $cartPackager,
            static::createStub(DiscountPackager::class),
            static::createStub(DiscountPackager::class),
            static::createStub(HtmlSanitizer::class)
        );
    }

    private function getProductRestrictedDiscountItem(Rule $productFilter, string $promotionId = 'promotion', string $discountId = 'discount'): LineItem
    {
        return $this->getDiscountItem($promotionId, $discountId)
            ->setPayloadValue('code', 'PROMO10')
            ->setPayloadValue('filter', [
                'considerAdvancedRules' => true,
                'sorterKey' => null,
                'applierKey' => 'ALL',
                'usageKey' => null,
                'pickerKey' => null,
            ])
            ->setPriceDefinition(new AbsolutePriceDefinition(-10.0, $productFilter));
    }

    private function getCartWithProduct(?string $productId = null): Cart
    {
        $product = new LineItem($this->ids->get('line-item-1'), LineItem::PRODUCT_LINE_ITEM_TYPE);
        $product->setLabel('Product');
        $product->setPriceDefinition(new AbsolutePriceDefinition(50.0));
        $product->setPrice(new CalculatedPrice(50.0, 50.0, new CalculatedTaxCollection(), new TaxRuleCollection()));

        if ($productId !== null) {
            $product->setReferencedId($productId);
        }

        $cart = new Cart('promotion-test');
        $cart->add($product);
        $cart->setPrice(new CartPrice(100, 100, 100, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));

        return $cart;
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
        $discountItemToBeExcluded->setPayloadValue('discountScope', PromotionDiscountEntity::SCOPE_CART);
        $discountItemToBeExcluded->setPayloadValue('discountType', PromotionDiscountEntity::TYPE_ABSOLUTE);
        $discountItemToBeExcluded->setPayloadValue('exclusions', []);
        $discountItemToBeExcluded->setPayloadValue('promotionId', $promotionId);
        $discountItemToBeExcluded->setReferencedId($promotionId);
        $discountItemToBeExcluded->setLabel('Discount');
        $discountItemToBeExcluded->setPriceDefinition(new AbsolutePriceDefinition(-10.0));

        return $discountItemToBeExcluded;
    }
}
