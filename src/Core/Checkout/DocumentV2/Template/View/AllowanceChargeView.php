<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\DocumentV2\Template\View;

use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\DocumentV2\Template\Calculation\NetAmount;
use Shopware\Core\Checkout\DocumentV2\Template\Enum\AllowanceChargeReason;
use Shopware\Core\Checkout\DocumentV2\Template\Enum\TaxCategory;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Promotion\Aggregate\PromotionDiscount\PromotionDiscountEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\FloatComparator;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;

/**
 * Precomputed view of a single allowance-or-charge entry.
 *
 * One entry is emitted per (source × tax breakdown row); the source can be a promotion/credit
 * line item or an order delivery's shipping cost. Positive `isCharge` marks the entry as a
 * charge; everything else is treated as an allowance.
 *
 * Promotion-based charges carry no reason code: `95` only exists in the allowance code list
 * (UNCL 5189), and the free-text reason satisfies EN 16931 on its own.
 *
 * Zero-amount rows are emitted to match v1 wire output.
 *
 * @internal
 */
#[Package('after-sales')]
final readonly class AllowanceChargeView
{
    public function __construct(
        public bool $isCharge,
        public float $actualAmount,
        public ?float $basisAmount,
        public ?float $calculationPercent,
        public ?AllowanceChargeReason $reasonCode,
        public string $reason,
        public TaxCategory $taxCategory,
        public float $taxRate,
    ) {
    }

    /**
     * @param list<LineItemView> $lineItems
     *
     * @return list<self>
     */
    public static function listFromOrder(OrderEntity $order, array $lineItems, ?TaxExemptionView $taxExemption = null): array
    {
        $isGross = NetAmount::isOrderGross($order);

        $views = [
            ...self::fromDeliveryCosts($order, $isGross, $taxExemption),
            ...self::fromPromotionLineItems($order, $isGross, $taxExemption),
        ];

        return [
            ...$views,
            ...self::fromRoundingDifferences($order, $isGross, $lineItems, $views, $taxExemption),
        ];
    }

    /**
     * @param list<LineItemView> $lineItems
     * @param list<self> $allowanceCharges
     *
     * @return list<self>
     */
    private static function fromRoundingDifferences(OrderEntity $order, bool $isGross, array $lineItems, array $allowanceCharges, ?TaxExemptionView $taxExemption): array
    {
        if ($order->getTaxCalculationType() !== SalesChannelDefinition::CALCULATION_TYPE_VERTICAL) {
            return [];
        }

        $maxRoundingErrorPerEntry = 0.5 / 10 ** ($order->getItemRounding()?->getDecimals() ?? 2);
        $views = [];

        foreach ($order->getPrice()->getCalculatedTaxes() as $tax) {
            $taxRate = $tax->getTaxRate();
            $documentNet = 0.0;
            $entryCount = 0;

            foreach ($lineItems as $lineItem) {
                if (FloatComparator::equals($lineItem->taxRate, $taxRate)) {
                    $documentNet += $lineItem->lineTotal;
                    ++$entryCount;
                }
            }

            foreach ($allowanceCharges as $allowanceCharge) {
                if (FloatComparator::equals($allowanceCharge->taxRate, $taxRate)) {
                    $documentNet += $allowanceCharge->isCharge ? $allowanceCharge->actualAmount : -$allowanceCharge->actualAmount;
                    ++$entryCount;
                }
            }

            $difference = round(NetAmount::fromTax($tax, null, $isGross) - $documentNet, 2);
            $maxRoundingDifference = $maxRoundingErrorPerEntry * ($entryCount + 1);

            if (FloatComparator::equals($difference, 0.0) || FloatComparator::greaterThan(abs($difference), $maxRoundingDifference)) {
                continue;
            }

            $views[] = new self(
                isCharge: $difference > 0.0,
                actualAmount: abs($difference),
                basisAmount: null,
                calculationPercent: null,
                reasonCode: null,
                reason: 'Rounding difference',
                taxCategory: TaxExemptionView::getTaxCategory($taxExemption, $taxRate),
                taxRate: $taxRate,
            );
        }

        return $views;
    }

    /**
     * @return list<self>
     */
    private static function fromDeliveryCosts(OrderEntity $order, bool $isGross, ?TaxExemptionView $taxExemption): array
    {
        $views = [];

        foreach ($order->getDeliveries() ?? [] as $delivery) {
            $shippingCosts = $delivery->getShippingCosts();
            $taxes = $shippingCosts->getCalculatedTaxes();

            if ($taxes->count() === 0) {
                $actualAmount = self::signedAmount(
                    true,
                    NetAmount::fromTax(null, $shippingCosts, $isGross)
                );

                $views[] = new self(
                    isCharge: true,
                    actualAmount: $actualAmount,
                    basisAmount: null,
                    calculationPercent: null,
                    reasonCode: AllowanceChargeReason::SHIPPING_AND_HANDLING,
                    reason: AllowanceChargeReason::SHIPPING_AND_HANDLING->defaultLabel(),
                    taxCategory: TaxExemptionView::getTaxCategory($taxExemption, 0.0),
                    taxRate: 0.0,
                );

                continue;
            }

            foreach ($taxes as $tax) {
                $actualAmount = self::signedAmount(
                    true,
                    NetAmount::fromTax($tax, $shippingCosts, $isGross)
                );

                $views[] = new self(
                    isCharge: true,
                    actualAmount: $actualAmount,
                    basisAmount: null,
                    calculationPercent: null,
                    reasonCode: AllowanceChargeReason::SHIPPING_AND_HANDLING,
                    reason: AllowanceChargeReason::SHIPPING_AND_HANDLING->defaultLabel(),
                    taxCategory: TaxExemptionView::getTaxCategory($taxExemption, $tax->getTaxRate()),
                    taxRate: $tax->getTaxRate(),
                );
            }
        }

        return $views;
    }

    /**
     * @return list<self>
     */
    private static function fromPromotionLineItems(OrderEntity $order, bool $isGross, ?TaxExemptionView $taxExemption): array
    {
        $views = [];
        self::appendPromotionLineItems($order->getLineItems(), $isGross, $views, $taxExemption);

        return $views;
    }

    /**
     * @param list<self> $views
     */
    private static function appendPromotionLineItems(
        ?OrderLineItemCollection $lineItems,
        bool $isGross,
        array &$views,
        ?TaxExemptionView $taxExemption,
    ): void {
        foreach ($lineItems ?? [] as $lineItem) {
            self::appendPromotionLineItem($lineItem, $isGross, $views, $taxExemption);
            self::appendPromotionLineItems($lineItem->getChildren(), $isGross, $views, $taxExemption);
        }
    }

    /**
     * @param list<self> $views
     */
    private static function appendPromotionLineItem(
        OrderLineItemEntity $lineItem,
        bool $isGross,
        array &$views,
        ?TaxExemptionView $taxExemption,
    ): void {
        if (!\in_array(
            $lineItem->getType(),
            [LineItem::PROMOTION_LINE_ITEM_TYPE, LineItem::DISCOUNT_LINE_ITEM, LineItem::CREDIT_LINE_ITEM_TYPE],
            true,
        )) {
            return;
        }

        $price = $lineItem->getPrice();

        if ($price === null) {
            return;
        }

        $payload = $lineItem->getPayload();

        $discountValue = (float) ($payload['value'] ?? 0);
        $maxValue = (float) ($payload['maxValue'] ?? 0);

        $isPercentage = ($payload['discountType'] ?? null) === PromotionDiscountEntity::TYPE_PERCENTAGE
            && !FloatComparator::equals(abs($price->getTotalPrice()), $maxValue);

        $isCharge = $price->getUnitPrice() >= 0;
        $taxes = $price->getCalculatedTaxes();

        if ($taxes->count() === 0) {
            $views[] = self::createPromotionView(
                $lineItem,
                $price,
                $isGross,
                $isCharge,
                $isPercentage,
                $discountValue,
                $taxExemption,
            );

            return;
        }

        foreach ($taxes as $tax) {
            $amount = self::signedAmount(
                $isCharge,
                NetAmount::fromTax($tax, $price, $isGross)
            );

            $basisAmount = $isPercentage && $discountValue !== 0.0
                ? $amount * 100 / $discountValue
                : null;

            $views[] = new self(
                isCharge: $isCharge,
                actualAmount: $amount,
                basisAmount: $basisAmount,
                calculationPercent: $isPercentage ? $discountValue : null,
                reasonCode: $isCharge ? null : AllowanceChargeReason::DISCOUNT,
                reason: $lineItem->getReferencedId() ?? ($lineItem->getLabel() ?: AllowanceChargeReason::DISCOUNT->defaultLabel()),
                taxCategory: TaxExemptionView::getTaxCategory($taxExemption, $tax->getTaxRate()),
                taxRate: $tax->getTaxRate(),
            );
        }
    }

    private static function createPromotionView(
        OrderLineItemEntity $lineItem,
        CalculatedPrice $price,
        bool $isGross,
        bool $isCharge,
        bool $isPercentage,
        float $discountValue,
        ?TaxExemptionView $taxExemption,
    ): self {
        $amount = self::signedAmount(
            $isCharge,
            NetAmount::fromTax(null, $price, $isGross)
        );

        $basisAmount = $isPercentage && $discountValue !== 0.0
            ? $amount * 100 / $discountValue
            : null;

        return new self(
            isCharge: $isCharge,
            actualAmount: $amount,
            basisAmount: $basisAmount,
            calculationPercent: $isPercentage ? $discountValue : null,
            reasonCode: $isCharge ? null : AllowanceChargeReason::DISCOUNT,
            reason: $lineItem->getReferencedId() ?? ($lineItem->getLabel() ?: AllowanceChargeReason::DISCOUNT->defaultLabel()),
            taxCategory: TaxExemptionView::getTaxCategory($taxExemption, 0.0),
            taxRate: 0.0,
        );
    }

    /**
     * Signed allowance/charge amount. Charges keep the source sign, allowances flip it, so the
     * amount is positive on a normal invoice and negative on a cancellation while the
     * charge/allowance indicator stays constant (the monetary totals and VAT breakdown rely on it).
     */
    private static function signedAmount(bool $isCharge, float $netAmount): float
    {
        return $isCharge ? $netAmount : -$netAmount;
    }
}
