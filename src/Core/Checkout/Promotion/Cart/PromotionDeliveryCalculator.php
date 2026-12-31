<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Promotion\Cart;

use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Cart\Delivery\Struct\Delivery;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryCollection;
use Shopware\Core\Checkout\Cart\Delivery\Struct\DeliveryPositionCollection;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Order\IdStruct;
use Shopware\Core\Checkout\Cart\Order\OrderConverter;
use Shopware\Core\Checkout\Cart\Price\PercentagePriceCalculator;
use Shopware\Core\Checkout\Cart\Price\QuantityPriceCalculator;
use Shopware\Core\Checkout\Cart\Price\Struct\AbsolutePriceDefinition;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\PercentagePriceDefinition;
use Shopware\Core\Checkout\Cart\Price\Struct\PriceCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Rule\CartRuleScope;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Promotion\Aggregate\PromotionDiscount\PromotionDiscountEntity;
use Shopware\Core\Checkout\Promotion\Cart\Error\PromotionNotEligibleError;
use Shopware\Core\Checkout\Promotion\PromotionException;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Container\AndRule;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Calculates discounts on deliveries
 * as calculation base we are always taking the delivery costs coming from the delivery calculator
 * this means if we have an absolute and percentage discount, the percentage discount is always
 * calculated with the deliveries coming from DeliveryCalculator even if absolute discounts have
 * reduced the delivery costs before
 * Shippingcosts 100
 * Absolute discount is 10 => Shippingcosts = 90
 * Percentage discount is 30 => Shippingcosts = 60 (Shippingcosts = 100 - (10 + 100 * 0.3))
 */
#[Package('checkout')]
class PromotionDeliveryCalculator
{
    use PromotionCartInformationTrait;
    use PromotionExclusionTrait;

    /**
     * @internal
     */
    public function __construct(
        private readonly QuantityPriceCalculator $quantityPriceCalculator,
        private readonly PercentagePriceCalculator $percentagePriceCalculator,
        private readonly PromotionItemBuilder $builder
    ) {
    }

    /**
     * Calculates discounts for delivery costs of cart
     * The calculation process will first determine if we have a delivery discount
     * (we use the same collector for all promotions)
     * after that it is calculating the shipping costs respecting absolute, fixed or percentage discounts
     *
     * @throws PromotionException
     * @throws CartException
     */
    public function calculate(LineItemCollection $discountLineItems, Cart $original, Cart $toCalculate, SalesChannelContext $context): void
    {
        $discountLineItems->sort(static function (LineItem $a, LineItem $b): int {
            return $b->getPayloadValue('priority') <=> $a->getPayloadValue('priority');
        });

        $notDiscountedDeliveriesValue = $toCalculate->getDeliveries()->getShippingCosts()->getTotalPriceAmount();

        // build exclusions list before reducing line items
        $exclusions = $this->buildExclusions($discountLineItems);
        $eligibility = [];

        // reduce discount lineItems if fixed price discounts are in collection
        $this->restorePriceDefinitions($discountLineItems);
        $checkedDiscountLineItems = $this->reduceDiscountLineItemsIfFixedPresent($discountLineItems, $toCalculate, $context);

        foreach ($checkedDiscountLineItems as $discountItem) {
            if ($notDiscountedDeliveriesValue <= 0.0) {
                continue;
            }

            if (!$discountItem->hasPayloadValue('discountScope')) {
                continue;
            }

            if ($discountItem->getPayloadValue('discountScope') !== PromotionDiscountEntity::SCOPE_DELIVERY) {
                continue;
            }

            $isEligible = $this->isRequirementValid($discountItem, $toCalculate, $context);
            $eligibility[$discountItem->getId()] = $isEligible;

            if (!$isEligible) {
                // hide the notEligibleErrors on automatic discounts
                if (!$this->isAutomaticDiscount($discountItem)) {
                    $name = $discountItem->getLabel() ?? $discountItem->getId();
                    if ($context->getCustomer() === null && $discountItem->getPayloadValue('hasPersonaRestriction') && $this->isPersonaRuleFailing($discountItem, $toCalculate, $context)) {
                        // @deprecated tag:v6.8.0 - The parameter $promotionId becomes required and non-nullable and moves to position two, after $name.
                        $toCalculate->addErrors(new PromotionNotEligibleError($name, 'not-logged-in', promotionId: $discountItem->getPayloadValue('promotionId')));
                    } else {
                        $ruleIds = \is_array($discountItem->getPayloadValue('conditionRuleIds'))
                            ? array_values($discountItem->getPayloadValue('conditionRuleIds'))
                            : [];
                        // @deprecated tag:v6.8.0 - The parameter $promotionId becomes required and non-nullable and moves to position two, after $name.
                        $toCalculate->addErrors(new PromotionNotEligibleError($name, null, $ruleIds, promotionId: $discountItem->getPayloadValue('promotionId')));
                    }
                }

                continue;
            }

            // if promotion is on exclusions stack it is ignored
            if (!$discountItem->hasPayloadValue('promotionId')) {
                continue;
            }

            if ($this->isExcluded($discountItem, $discountLineItems, $exclusions, $eligibility, $toCalculate, $context)) {
                // @deprecated tag:v6.8.0 - The parameter $promotionId becomes required and non-nullable and moves to position two, after $name.
                $toCalculate->addErrors(new PromotionNotEligibleError($discountItem->getDescription() ?? $discountItem->getId(), promotionId: $discountItem->getPayloadValue('promotionId')));

                continue;
            }

            $deliveryItemAdded = $this->calculateDeliveryPromotion($toCalculate, $discountItem, $context, $notDiscountedDeliveriesValue);

            if ($deliveryItemAdded) {
                // ensure that a lineItem will be added to cart if a discount has been added
                $this->addFakeLineitem($toCalculate, $discountItem, $context);
                $this->addPromotionAddedNotice($original, $toCalculate, $discountItem);
            } else {
                $this->addPromotionDeletedNotice($original, $toCalculate, $discountItem);
            }
        }
    }

    /**
     * Any delivery discount will be replaced by a proper delivery and a fake line item ({@see addFakeLineitem}).
     * To be able to recalculate a cart with copied discount line items,
     * the original price definitions need to be restored.
     */
    private function restorePriceDefinitions(LineItemCollection $items): void
    {
        foreach ($items as $item) {
            if (!$item->getPriceDefinition() instanceof QuantityPriceDefinition) {
                continue;
            }

            if ($item->getPayloadValue('discountScope') !== PromotionDiscountEntity::SCOPE_DELIVERY) {
                continue;
            }

            $type = $item->getPayloadValue('discountType');
            $value = $item->getPayloadValue('value');

            // "0" is a valid value (e.g. free shipping); skip only when unset or non-numeric
            if ($type === null || !is_numeric($value)) {
                continue;
            }

            $definition = match ($type) {
                PromotionDiscountEntity::TYPE_ABSOLUTE, PromotionDiscountEntity::TYPE_FIXED_UNIT => new AbsolutePriceDefinition((float) $value),
                PromotionDiscountEntity::TYPE_PERCENTAGE => new PercentagePriceDefinition((float) $value),
                default => $item->getPriceDefinition(),
            };

            $item->setPriceDefinition($definition);
        }
    }

    /**
     * function reduces discountLineItems if a fixed price lineItem is in collection.
     * If fixed price discount lineItems are in collection:
     * a collection with only one lineItem is returned.
     * if there are more than one fixed price lineItems the lowest fixed price discount lineItem is returned
     * fixed price lineItems that do not apply to the current cart are ignored when picking that lowest one
     * if no fixed price discount lineItems are in collection all discounts are returned
     */
    private function reduceDiscountLineItemsIfFixedPresent(LineItemCollection $discountLineItems, Cart $toCalculate, SalesChannelContext $context): LineItemCollection
    {
        // filter all discountLineItems by scope delivery and type fixed price
        $fixedPricesDiscountLineItems = $discountLineItems->filter(static function (LineItem $discountLineItem): bool {
            if (!$discountLineItem->hasPayloadValue('discountScope') || !$discountLineItem->hasPayloadValue('discountType')) {
                return false;
            }

            if ($discountLineItem->getPayloadValue('discountScope') !== PromotionDiscountEntity::SCOPE_DELIVERY) {
                return false;
            }

            return $discountLineItem->getPayloadValue('discountType') === PromotionDiscountEntity::TYPE_FIXED_UNIT;
        });

        // if there are no fixed price lineItems we may return all discount line items and calculate them
        if ($fixedPricesDiscountLineItems->count() === 0) {
            return $discountLineItems;
        }

        $fixedPricesDiscountLineItems = $fixedPricesDiscountLineItems->filter(
            fn (LineItem $discountLineItem): bool => $this->isRequirementValid($discountLineItem, $toCalculate, $context)
        );

        // none of them applies, so the remaining discounts keep their chance and the calculation loop reports the errors
        if ($fixedPricesDiscountLineItems->count() === 0) {
            return $discountLineItems;
        }

        // if there is one fixed price lineItem we return the filtered collection and calculate it
        if ($fixedPricesDiscountLineItems->count() === 1) {
            return $fixedPricesDiscountLineItems;
        }

        // if there are more than one fixed price lineitems in filtered collection
        // we are sorting all by lowest fixed price (lowest price to beginning)
        $fixedPricesDiscountLineItems->sort(static function (LineItem $discountA, LineItem $discountB): int {
            $priceDefA = $discountA->getPriceDefinition();
            $priceDefB = $discountB->getPriceDefinition();

            if (!$priceDefA instanceof AbsolutePriceDefinition) {
                throw PromotionException::invalidPriceDefinition((string) $discountA->getLabel(), $discountA->getReferencedId());
            }
            if (!$priceDefB instanceof AbsolutePriceDefinition) {
                throw PromotionException::invalidPriceDefinition((string) $discountB->getLabel(), $discountB->getReferencedId());
            }

            if ($priceDefA->getPrice() === $priceDefB->getPrice()) {
                return 0;
            }

            // Pricedefinition prices are always negative in discounts. To be compliant with
            // this
            if (abs($priceDefA->getPrice()) < abs($priceDefB->getPrice())) {
                return -1;
            }

            return 1;
        });

        if ($fixedPricesDiscountLineItems->first() === null) {
            return new LineItemCollection();
        }

        // now we return a collection with the first price discountLineItem
        // of filtered and sorted discount lineItems
        return new LineItemCollection([$fixedPricesDiscountLineItems->first()]);
    }

    private function isPersonaRuleFailing(LineItem $lineItem, Cart $cart, SalesChannelContext $context): bool
    {
        $requirement = $lineItem->getRequirement();
        if (!$requirement instanceof AndRule) {
            return true;
        }

        foreach ($requirement->getRules() as $rule) {
            if ($rule instanceof PromotionPersonaRule) {
                return !$rule->match(new CartRuleScope($cart, $context));
            }
        }

        return false;
    }

    /**
     * Validates the included requirements and returns if the
     * line item is allowed to be added to the actual cart.
     */
    private function isRequirementValid(LineItem $lineItem, Cart $calculated, SalesChannelContext $context): bool
    {
        // if we dont have any requirement
        // it's obviously valid
        if (!$lineItem->getRequirement()) {
            return true;
        }

        $scopeWithoutLineItem = new CartRuleScope($calculated, $context);

        return $lineItem->getRequirement()->match($scopeWithoutLineItem);
    }

    /**
     * calculate the discount on deliveries for a discount
     */
    private function calculateDeliveryPromotion(Cart $toCalculate, LineItem $discountLineItem, SalesChannelContext $context, float $notDiscountedShippingCosts): bool
    {
        $deliveries = $toCalculate->getDeliveries();

        $discountType = $discountLineItem->getPayloadValue('discountType');

        $originalPriceDefinition = $discountLineItem->getPriceDefinition();

        $discountAdded = false;

        switch ($discountType) {
            case PromotionDiscountEntity::TYPE_ABSOLUTE:
                if (!$originalPriceDefinition instanceof AbsolutePriceDefinition) {
                    throw PromotionException::invalidPriceDefinition((string) $discountLineItem->getLabel(), $discountLineItem->getReferencedId());
                }

                $discountAdded = $this->calculateAbsolute($deliveries, $originalPriceDefinition, $context, $discountLineItem->getId());

                break;
            case PromotionDiscountEntity::TYPE_PERCENTAGE:
                if (!$originalPriceDefinition instanceof PercentagePriceDefinition) {
                    throw PromotionException::invalidPriceDefinition((string) $discountLineItem->getLabel(), $discountLineItem->getReferencedId());
                }

                $discountMaxValue = '';

                if ($discountLineItem->hasPayloadValue('maxValue')) {
                    $discountMaxValue = $discountLineItem->getPayloadValue('maxValue');
                }

                $discountAdded = $this->calculatePercentage($deliveries, $originalPriceDefinition, $context, $discountMaxValue, $discountLineItem->getId());

                break;
            case PromotionDiscountEntity::TYPE_FIXED_UNIT:
                if (!$originalPriceDefinition instanceof AbsolutePriceDefinition) {
                    throw PromotionException::invalidPriceDefinition((string) $discountLineItem->getLabel(), $discountLineItem->getReferencedId());
                }

                $discountAdded = $this->calculateFixedDiscount($deliveries, $originalPriceDefinition, $context, $notDiscountedShippingCosts, $discountLineItem->getId());

                break;
        }

        return $discountAdded;
    }

    /**
     * calculate the discount on all deliveries for a discount of type absolute
     */
    private function calculateAbsolute(DeliveryCollection $deliveries, AbsolutePriceDefinition $definition, SalesChannelContext $context, string $discountId): bool
    {
        $deliveryAdded = false;
        // get discount value
        $reduceValue = abs($definition->getPrice());

        // get shipping costs
        $maxReducedPrice = $deliveries->getShippingCosts()->getTotalPriceAmount();

        // make sure that discount value is not higher than shipping costs, reduce them if necessary
        if ($reduceValue > $maxReducedPrice) {
            $reduceValue = $maxReducedPrice;
        }

        // now iterate over deliveries collection
        foreach ($deliveries as $delivery) {
            // if reduceValue is 0, we may not reduce shipping costs any more
            if ($reduceValue === 0) {
                continue;
            }

            // get shippingCost of the delivery
            $deliveryShippingPrice = $delivery->getShippingCosts()->getTotalPrice();

            // do not discount our previously added disounts (only these may be lower than 0)
            if ($deliveryShippingPrice < 0) {
                continue;
            }

            // beware that our discount may not reduce shipping costs beneath 0
            if ($reduceValue >= $deliveryShippingPrice) {
                // would reduce shipping costs under 0, only discount delivery shipping costs
                $calculateDefinition = new QuantityPriceDefinition(-1 * $deliveryShippingPrice, $delivery->getShippingCosts()->getTaxRules());
                // add a discount delivery item to the collection
                $this->addDiscountDeliveryItem($deliveries, $delivery, $this->quantityPriceCalculator->calculate($calculateDefinition, $context), $discountId);
                $deliveryAdded = true;
                // reduce the discount value by shippingcosts (we may only reduce them to shippingcosts)
                $reduceValue -= $deliveryShippingPrice;

                continue;
            }

            // we may reduce shipping costs by reduceValue
            $calculateDefinition = new QuantityPriceDefinition(-1 * $reduceValue, $delivery->getShippingCosts()->getTaxRules());
            // add a discount delivery item to the collection
            $this->addDiscountDeliveryItem($deliveries, $delivery, $this->quantityPriceCalculator->calculate($calculateDefinition, $context), $discountId);
            $deliveryAdded = true;
            // the amount of reduceValue has been added completely, set it to 0
            $reduceValue = 0;
        }

        return $deliveryAdded;
    }

    /**
     * calculate the discount on all deliveries for a discount of type percentage
     */
    private function calculatePercentage(DeliveryCollection $deliveries, PercentagePriceDefinition $definition, SalesChannelContext $context, string $maxValue, string $discountId): bool
    {
        $deliveryAdded = false;
        $reduceValue = abs($definition->getPercentage());

        // we may only discount the available shipping costs (these may be reduced by another discount before)
        $maxReducedPrice = $deliveries->getShippingCosts()->getTotalPriceAmount();

        if ($maxValue !== '') {
            $castedMaxValue = (float) $maxValue;

            if ($castedMaxValue < $maxReducedPrice) {
                $maxReducedPrice = $castedMaxValue;
            }
        }

        foreach ($deliveries as $delivery) {
            // perecentage discounts always take the shippingCosts from DeliveryCalculator as base
            $price = $this->percentagePriceCalculator->calculate($reduceValue, new PriceCollection([$delivery->getShippingCosts()]), $context);

            $discountPrice = $price->getTotalPrice();

            // as percentage base may be higher than available shipping costs, the calculated price may be beneath the maxReducePrice
            // in this case we are reducing discount value to maxReducePrice
            if ($discountPrice > $maxReducedPrice) {
                $discountPrice = $maxReducedPrice;
            }

            $calculateDefinition = new QuantityPriceDefinition(-1 * $discountPrice, $delivery->getShippingCosts()->getTaxRules());
            // add a discount delivery item to the collection
            $this->addDiscountDeliveryItem($deliveries, $delivery, $this->quantityPriceCalculator->calculate($calculateDefinition, $context), $discountId);
            $deliveryAdded = true;
        }

        return $deliveryAdded;
    }

    /**
     * calculate the discount on all deliveries for a discount of type fixed
     */
    private function calculateFixedDiscount(DeliveryCollection $deliveries, AbsolutePriceDefinition $definition, SalesChannelContext $context, float $notDiscountedShippingCosts, string $discountId): bool
    {
        $deliveryAdded = false;
        $fixedPrice = abs($definition->getPrice());

        // get shipping costs and set them as maximum value that may be discounted
        $maxReducedPrice = $deliveries->getShippingCosts()->getTotalPriceAmount();

        if ($maxReducedPrice <= $fixedPrice) {
            return $deliveryAdded;
        }

        $dynamicDiscountPriceValue = $notDiscountedShippingCosts - $fixedPrice;

        if ($maxReducedPrice < $dynamicDiscountPriceValue) {
            $dynamicDiscountPriceValue = $maxReducedPrice - $fixedPrice;
        }

        foreach ($deliveries as $delivery) {
            // if the value of dynamicDiscountPriceValue is 0 we have created
            // enough delivery discounts before
            if ($dynamicDiscountPriceValue === 0) {
                continue;
            }

            // get shippingCost of the delivery
            $deliveryShippingPrice = $delivery->getShippingCosts()->getTotalPrice();

            // do not discount our previously added disounts (only these may be lower than 0)
            if ($deliveryShippingPrice < 0) {
                continue;
            }

            // beware that our discount may not reduce shipping costs beneath 0
            if ($dynamicDiscountPriceValue >= $deliveryShippingPrice) {
                // would reduce shipping costs under 0, only discount delivery shipping costs
                $calculateDefinition = new QuantityPriceDefinition(-1 * $deliveryShippingPrice, $delivery->getShippingCosts()->getTaxRules());
                // add a discount delivery item to the collection
                $this->addDiscountDeliveryItem($deliveries, $delivery, $this->quantityPriceCalculator->calculate($calculateDefinition, $context), $discountId);
                $deliveryAdded = true;
                // reduce the discount value by shippingcosts (we may only reduce them to shippingcosts)
                $dynamicDiscountPriceValue -= $deliveryShippingPrice;

                continue;
            }

            // we may reduce shipping costs by reduceValue
            $calculateDefinition = new QuantityPriceDefinition(-1 * $dynamicDiscountPriceValue, $delivery->getShippingCosts()->getTaxRules());
            // add a discount delivery item to the collection
            $this->addDiscountDeliveryItem($deliveries, $delivery, $this->quantityPriceCalculator->calculate($calculateDefinition, $context), $discountId);
            $deliveryAdded = true;
            // the amount of reduceValue has been added completely, set it to 0
            $dynamicDiscountPriceValue = 0;
        }

        return $deliveryAdded;
    }

    /**
     * add a discount delivery item to DeliveryCollection $deliveries
     */
    private function addDiscountDeliveryItem(DeliveryCollection $deliveries, Delivery $delivery, CalculatedPrice $price, string $discountId): void
    {
        if ($price->getTotalPrice() >= 0) {
            return;
        }

        $idStruct = $delivery->getExtensionOfType(OrderConverter::ORIGINAL_ADDRESS_ID, IdStruct::class);
        $versionIdStruct = $delivery->getExtensionOfType(OrderConverter::ORIGINAL_ADDRESS_VERSION_ID, IdStruct::class);

        $identifier = $delivery->getIdentifier();

        // Own empty positions: never share the base delivery's order_delivery_position rows.
        // @deprecated tag:v6.8.0 - Remove Feature::silent(), every base delivery has an identifier
        $delivery = Feature::silent('v6.8.0.0', static fn (): Delivery => new Delivery(
            new DeliveryPositionCollection(),
            $delivery->getDeliveryDate(),
            $delivery->getShippingMethod(),
            $delivery->getLocation(),
            $price,
            $identifier === null ? null : $identifier . '-' . $discountId
        ));

        if ($idStruct instanceof IdStruct) {
            $delivery->addExtension(OrderConverter::ORIGINAL_ADDRESS_ID, $idStruct);
        }

        if ($versionIdStruct instanceof IdStruct) {
            $delivery->addExtension(OrderConverter::ORIGINAL_ADDRESS_VERSION_ID, $versionIdStruct);
        }

        $deliveries->add($delivery);
    }

    /**
     * if we have a discount with scope delivery we add a lineItem in cart with price 0
     *
     * @throws CartException
     */
    private function addFakeLineitem(Cart $toCalculate, LineItem $discount, SalesChannelContext $context): void
    {
        // filter all cart line items with the code
        $lineItems = $toCalculate->getLineItems()->filterType(PromotionProcessor::LINE_ITEM_TYPE)->filter(static fn (LineItem $discountLineItem): bool => $discountLineItem->getId() === $discount->getId());

        // if we have a line item in cart for this discount, it is already stored and we do not need to add
        // another lineitem
        if ($lineItems->count() > 0) {
            return;
        }

        $priceDefinition = new QuantityPriceDefinition(0, new TaxRuleCollection(), 1);
        $price = $this->quantityPriceCalculator->calculate($priceDefinition, $context);

        $promotionItem = $this->builder->buildDeliveryPlaceholderLineItem($discount, $priceDefinition, $price);

        $toCalculate->addLineItems(new LineItemCollection([$promotionItem]));
    }

    private function isAutomaticDiscount(LineItem $discountItem): bool
    {
        $code = $discountItem->getPayloadValue('code');

        return $code === null || $code === '';
    }
}
