<?php declare(strict_types=1);

namespace Shopware\Storefront\Framework\Twig\Extension;

use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Composition\DiscountCompositionBuilder;
use Shopware\Core\Checkout\Promotion\Cart\Discount\Composition\DiscountCompositionItem;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * @internal
 */
#[Package('discovery')]
class AnalyticsPriceExtension extends AbstractExtension
{
    public function __construct(private readonly DiscountCompositionBuilder $compositionBuilder)
    {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('sw_analytics_unit_discounts', $this->getUnitDiscounts(...)),
            new TwigFunction('sw_analytics_amount', $this->getAmount(...)),
        ];
    }

    /**
     * Reads the discounts from the composition of the promotions, which refers to the line items of the cart.
     * An order line item keeps the id it had in the cart as its identifier.
     *
     * @param iterable<mixed> $lineItems
     *
     * @return array<string, float> the promotion discount per unit, indexed by line item id
     */
    public function getUnitDiscounts(iterable $lineItems): array
    {
        $products = [];
        $discounts = [];

        foreach ($lineItems as $lineItem) {
            if (!$lineItem instanceof LineItem && !$lineItem instanceof OrderLineItemEntity) {
                continue;
            }

            if ($lineItem->getType() !== LineItem::PROMOTION_LINE_ITEM_TYPE) {
                $products[] = $lineItem;

                continue;
            }

            $composition = $lineItem->getPayload()['composition'] ?? [];
            $price = $lineItem->getPrice();
            if (!$price?->getTotalPrice()) {
                continue;
            }

            $items = [];
            foreach ($composition as $item) {
                $items[] = new DiscountCompositionItem($item['id'], $item['quantity'], $item['discount']);
            }

            // Only the price of the promotion is rounded, the discounts of the composition are not
            foreach ($this->compositionBuilder->adjustCompositionItemValues($price, $items) as $item) {
                $discounts[$item->getId()] = ($discounts[$item->getId()] ?? 0.0) + $item->getDiscountValue();
            }
        }

        $unitDiscounts = [];
        foreach ($products as $product) {
            $cartId = $product instanceof OrderLineItemEntity ? $product->getIdentifier() : $product->getId();

            if (isset($discounts[$cartId])) {
                $unitDiscounts[$product->getId()] = $discounts[$cartId] / $product->getQuantity();
            }
        }

        return $unitDiscounts;
    }

    /**
     * Analytics reports amounts without tax, for customers with gross prices as well.
     *
     * @param CalculatedPrice|null $price the price the amount is a part of, such as its unit price or a discount on it
     */
    public function getAmount(?float $amount, ?CalculatedPrice $price, ?string $taxStatus): ?float
    {
        // @deprecated tag:v6.8.0 - Remove the feature check, analytics never reports gross amounts then
        if (!Feature::isActive('v6.8.0.0') || $taxStatus !== CartPrice::TAX_STATE_GROSS || !$amount || !$price?->getTotalPrice()) {
            return $amount;
        }

        return $amount * (1 - $price->getCalculatedTaxes()->getAmount() / $price->getTotalPrice());
    }
}
