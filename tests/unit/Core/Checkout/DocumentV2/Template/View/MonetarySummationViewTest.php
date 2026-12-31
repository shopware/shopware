<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\DocumentV2\Template\View;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\DocumentV2\DocumentV2Exception;
use Shopware\Core\Checkout\DocumentV2\Template\Enum\AllowanceChargeReason;
use Shopware\Core\Checkout\DocumentV2\Template\Enum\TaxCategory;
use Shopware\Core\Checkout\DocumentV2\Template\Enum\UnitCode;
use Shopware\Core\Checkout\DocumentV2\Template\View\AllowanceChargeView;
use Shopware\Core\Checkout\DocumentV2\Template\View\LineItemView;
use Shopware\Core\Checkout\DocumentV2\Template\View\MonetarySummationView;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Shopware\Core\Test\Annotation\DisabledFeatures;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(MonetarySummationView::class)]
class MonetarySummationViewTest extends TestCase
{
    public function testFromOrderSumsLineAndAllowanceTotalsAndDerivesTax(): void
    {
        $order = $this->createOrder(amountTotal: 100.0, amountNet: 87.03, currency: 'EUR');

        $lineItems = [$this->createLineItem(lineTotal: 84.03)];
        $allowanceCharges = [$this->createCharge(8.0), $this->createAllowance(5.0)];

        $sum = MonetarySummationView::fromOrder($order, $lineItems, $allowanceCharges);

        static::assertSame(84.03, $sum->lineTotal);
        static::assertSame(8.0, $sum->chargeTotal);
        static::assertSame(5.0, $sum->allowanceTotal);
        static::assertSame(87.03, $sum->taxBasisTotal);
        static::assertEqualsWithDelta(12.97, $sum->taxTotal, 0.001);
        static::assertSame(100.0, $sum->grandTotal);
        static::assertSame('EUR', $sum->currencyCode);
        static::assertEqualsWithDelta(0.0, $sum->rounding, 0.001);
    }

    public function testFromOrderTreatsOrderAsUnpaidWithoutTransaction(): void
    {
        $order = $this->createOrder(amountTotal: 100.0, amountNet: 100.0, currency: 'EUR');

        $sum = MonetarySummationView::fromOrder($order, [], []);

        static::assertSame(0.0, $sum->prepaid);
        static::assertSame(100.0, $sum->duePayable);
    }

    public function testFromOrderTreatsOrderAsPaidWhenTransactionStateMatches(): void
    {
        $order = $this->createOrder(amountTotal: 100.0, amountNet: 100.0, currency: 'EUR');
        $order->setPrimaryOrderTransaction($this->createTransactionWithState('paid'));

        $sum = MonetarySummationView::fromOrder($order, [], []);

        static::assertSame(100.0, $sum->prepaid);
        static::assertSame(0.0, $sum->duePayable);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testFromOrderUsesLastTransactionForPaidAmountWhenV68IsInactive(): void
    {
        $order = $this->createOrder(amountTotal: 100.0, amountNet: 100.0, currency: 'EUR');
        $order->setTransactions(new OrderTransactionCollection([$this->createTransactionWithState('paid')]));

        $sum = MonetarySummationView::fromOrder($order, [], []);

        static::assertSame(100.0, $sum->prepaid);
        static::assertSame(0.0, $sum->duePayable);
    }

    #[TestWith(['open', 0.0, 11.05])]
    #[TestWith(['paid', 11.05, 0.0])]
    public function testFromOrderWritesCashRoundingDifferenceAsRounding(string $state, float $prepaid, float $duePayable): void
    {
        $order = $this->createOrder(amountTotal: 11.05, amountNet: 9.27, currency: 'CHF');
        $order->setPrice(new CartPrice(
            9.27,
            11.05,
            11.03,
            new CalculatedTaxCollection([new CalculatedTax(1.76, 19.0, 11.03)]),
            new TaxRuleCollection(),
            CartPrice::TAX_STATE_GROSS,
            11.03,
        ));
        $order->setPrimaryOrderTransaction($this->createTransactionWithState($state));

        $sum = MonetarySummationView::fromOrder($order, [$this->createLineItem(lineTotal: 9.27)], []);

        static::assertEqualsWithDelta(1.76, $sum->taxTotal, 0.001);
        static::assertEqualsWithDelta(11.03, $sum->grandTotal, 0.001);
        static::assertEqualsWithDelta(0.02, $sum->rounding, 0.001);
        static::assertSame($prepaid, $sum->prepaid);
        static::assertEqualsWithDelta($duePayable, $sum->duePayable, 0.001);
    }

    #[TestWith([10.055, 10.06, 8.45, 1.605, 1.61, 10.06, 0.0])]
    #[TestWith([10.055, 10.055, 8.45, 1.605, 1.61, 10.06, 0.0])]
    #[TestWith([10.105, 10.10, 8.492, 1.613, 1.61, 10.10, 0.0])]
    #[TestWith([10.053, 10.05, 8.448, 1.605, 1.61, 10.06, -0.01])]
    #[TestWith([11.025, 11.05, 9.265, 1.76, 1.76, 11.03, 0.02])]
    public function testFromOrderAddsUpTheAmountsWithTwoDecimals(float $rawTotal, float $total, float $net, float $tax, float $taxTotal, float $grandTotal, float $rounding): void
    {
        $order = $this->createOrder(amountTotal: $total, amountNet: $net, currency: 'EUR');
        $order->setPrice(new CartPrice(
            $net,
            $total,
            $rawTotal,
            new CalculatedTaxCollection([new CalculatedTax($tax, 19.0, $rawTotal)]),
            new TaxRuleCollection(),
            CartPrice::TAX_STATE_GROSS,
            $rawTotal,
        ));

        $sum = MonetarySummationView::fromOrder($order, [$this->createLineItem(lineTotal: $net)], []);

        static::assertEqualsWithDelta($taxTotal, $sum->taxTotal, 0.0001);
        static::assertEqualsWithDelta($grandTotal, $sum->grandTotal, 0.0001);
        static::assertEqualsWithDelta($rounding, $sum->rounding, 0.0001);
        static::assertEqualsWithDelta($total, $sum->duePayable, 0.0001);
    }

    public function testFromOrderThrowsWhenCurrencyMissing(): void
    {
        $order = $this->createOrder(amountTotal: 0.0, amountNet: 0.0, currency: null);

        $this->expectExceptionObject(DocumentV2Exception::invalidOrderData(
            $order->getId(),
            'currency',
            'Order has no currency assigned.',
        ));

        MonetarySummationView::fromOrder($order, [], []);
    }

    private function createOrder(float $amountTotal, float $amountNet, ?string $currency): OrderEntity
    {
        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setAmountTotal($amountTotal);
        $order->setAmountNet($amountNet);
        $order->setPrice(new CartPrice(
            $amountNet,
            $amountTotal,
            $amountNet,
            new CalculatedTaxCollection([new CalculatedTax($amountTotal - $amountNet, 19.0, $amountTotal)]),
            new TaxRuleCollection(),
            CartPrice::TAX_STATE_GROSS,
        ));

        if ($currency !== null) {
            $currencyEntity = new CurrencyEntity();
            $currencyEntity->setUniqueIdentifier(Uuid::randomHex());
            $currencyEntity->setIsoCode($currency);
            $order->setCurrency($currencyEntity);
        }

        return $order;
    }

    private function createLineItem(float $lineTotal): LineItemView
    {
        return new LineItemView(
            lineId: '1',
            productNumber: null,
            ean: null,
            name: 'item',
            quantity: 1.0,
            basisQuantity: 1.0,
            unitCode: UnitCode::PIECE->value,
            netUnitPrice: $lineTotal,
            lineTotal: $lineTotal,
            taxCategory: TaxCategory::STANDARD_RATE,
            taxRate: 19.0,
        );
    }

    private function createCharge(float $amount): AllowanceChargeView
    {
        return new AllowanceChargeView(
            isCharge: true,
            actualAmount: $amount,
            basisAmount: null,
            calculationPercent: null,
            reasonCode: AllowanceChargeReason::SHIPPING_AND_HANDLING,
            reason: AllowanceChargeReason::SHIPPING_AND_HANDLING->defaultLabel(),
            taxCategory: TaxCategory::STANDARD_RATE,
            taxRate: 19.0,
        );
    }

    private function createAllowance(float $amount): AllowanceChargeView
    {
        return new AllowanceChargeView(
            isCharge: false,
            actualAmount: $amount,
            basisAmount: null,
            calculationPercent: null,
            reasonCode: AllowanceChargeReason::DISCOUNT,
            reason: 'PROMO',
            taxCategory: TaxCategory::STANDARD_RATE,
            taxRate: 19.0,
        );
    }

    private function createTransactionWithState(string $technicalName): OrderTransactionEntity
    {
        $state = new StateMachineStateEntity();
        $state->setUniqueIdentifier(Uuid::randomHex());
        $state->setTechnicalName($technicalName);

        $transaction = new OrderTransactionEntity();
        $transaction->setUniqueIdentifier(Uuid::randomHex());
        $transaction->setStateMachineState($state);

        return $transaction;
    }
}
