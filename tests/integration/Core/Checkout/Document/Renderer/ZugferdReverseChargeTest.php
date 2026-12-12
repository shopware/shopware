<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Document\Renderer;

use horstoeko\zugferd\ZugferdDocumentPdfReader;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Document\FileGenerator\FileTypes;
use Shopware\Core\Checkout\Document\Renderer\ZugferdCancellationInvoiceRenderer;
use Shopware\Core\Checkout\Document\Renderer\ZugferdCreditNoteRenderer;
use Shopware\Core\Checkout\Document\Renderer\ZugferdEmbeddedCancellationInvoiceRenderer;
use Shopware\Core\Checkout\Document\Renderer\ZugferdEmbeddedCreditNoteRenderer;
use Shopware\Core\Checkout\Document\Renderer\ZugferdRenderer;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Integration\Traits\SnapshotTesting;
use Shopware\Tests\Integration\Core\Checkout\Document\IntraCommunitySupplyTrait;

/**
 * The ZUGFeRD XML of the legacy document pipeline states reverse charge with VAT category AE for a tax-free order
 * whose products are all digital.
 *
 * @internal
 */
#[Package('after-sales')]
class ZugferdReverseChargeTest extends TestCase
{
    use IntraCommunitySupplyTrait;
    use SnapshotTesting;

    protected function setUp(): void
    {
        $this->setUpIntraCommunitySupply();
    }

    public function testReverseChargeIsStatedOnEveryDocument(): void
    {
        // The snapshots were taken with the label off, so they also prove that the label does not change the XML
        foreach (['invoice', 'storno', 'credit_note'] as $configType) {
            $this->changeDocumentConfig($configType, ['displayAdditionalNoteDelivery' => true]);
        }
        $orderId = $this->placeReverseChargeOrder();
        $invoiceId = $this->createInvoice($orderId);

        $invoice = $this->render(ZugferdRenderer::TYPE, $orderId, $invoiceId);
        $this->assertReverseCharge($invoice, '100.00');
        $this->assertTotals($invoice, '100.00');
        $this->assertXsdValid($invoice);
        $this->assertSnapshot('zugferd_invoice_reverse_charge', [['type' => self::TYPE_XML, 'actual' => $invoice]]);

        $cancellationInvoice = $this->render(ZugferdCancellationInvoiceRenderer::TYPE, $orderId, $invoiceId);
        $this->assertReverseCharge($cancellationInvoice, '-100.00');
        $this->assertTotals($cancellationInvoice, '-100.00');
        $this->assertXsdValid($cancellationInvoice);
        $this->assertSnapshot('zugferd_cancellation_invoice_reverse_charge', [['type' => self::TYPE_XML, 'actual' => $cancellationInvoice]]);
        $this->assertReverseCharge($this->renderEmbeddedXml(ZugferdEmbeddedCancellationInvoiceRenderer::TYPE, $orderId, $invoiceId), '-100.00');

        $this->addCreditItemToOrder($orderId);
        // The renders above memoized this order's decision, which would hide a credit note that decides on its narrowed order
        $this->resetIntraCommunityDecision();
        $creditNote = $this->render(ZugferdCreditNoteRenderer::TYPE, $orderId, $invoiceId);
        static::assertSame(['credit'], self::values($creditNote, '//ram:IncludedSupplyChainTradeLineItem//ram:Name'));
        $this->assertReverseCharge($creditNote, '10.00');
        $this->assertXsdValid($creditNote);
        $this->assertSnapshot('zugferd_credit_note_reverse_charge', [['type' => self::TYPE_XML, 'actual' => $creditNote]]);
        $this->assertReverseCharge($this->renderEmbeddedXml(ZugferdEmbeddedCreditNoteRenderer::TYPE, $orderId, $invoiceId), '10.00');

        static::getContainer()->get('customer.repository')->update([[
            'id' => $this->customerId,
            'vatIds' => [self::SELLER_VAT_ID],
            'defaultBillingAddressId' => $this->addressIds['DE'],
        ]], $this->context);

        $this->assertReverseCharge($this->render(ZugferdRenderer::TYPE, $orderId), '90.00');
    }

    public function testTheExemptionFollowsTheProductsOfTheOrder(): void
    {
        $digitalOrderId = $this->placeReverseChargeOrderWithDelivery();
        $xml = $this->render(ZugferdRenderer::TYPE, $digitalOrderId);

        $allowance = '//ram:SpecifiedTradeAllowanceCharge[ram:ChargeIndicator/udt:Indicator="false"]/ram:CategoryTradeTax';
        static::assertSame(['AE'], self::values($xml, $allowance . '/ram:CategoryCode'));
        $this->assertReverseCharge($xml, '90.00');
        static::assertStringNotContainsString('VATEX-EU-IC', $xml);
        static::assertSame([$this->getShippingDateLatest($digitalOrderId)], self::values($xml, '//ram:ActualDeliverySupplyChainEvent//udt:DateTimeString'));

        $mixedOrderId = $this->placeMixedOrder();
        $xml = $this->render(ZugferdRenderer::TYPE, $mixedOrderId);

        $this->assertCategory($xml, 'K', '0.00');
        $this->assertExemptBreakdown($xml, '210.00');
        $this->assertVatIds($xml, self::FOREIGN_VAT_ID);
        $this->assertDeliverTo($xml, $mixedOrderId);
    }

    public function testAnOrderWithoutReverseChargeKeepsTheRateBasedCategory(): void
    {
        $billingRateOrderId = $this->placeOrderWithoutReverseCharge(['shippingCountry' => 'CH', 'vatIds' => []]);
        $this->assertNoIntraCommunitySupply($this->render(ZugferdRenderer::TYPE, $billingRateOrderId), 'S', '20.00');

        $sellerRateOrderId = $this->placeOrderWithoutReverseCharge(['shippingCountry' => 'CH', 'vatIds' => [self::SELLER_VAT_ID]]);
        $this->assertNoIntraCommunitySupply($this->render(ZugferdRenderer::TYPE, $sellerRateOrderId), 'S');

        // The default French pattern requires the country code since 6.6, the one shipped before did not
        $taxFreeOrderId = $this->placeOrderWithoutReverseCharge(['shippingCountry' => 'DE', 'vatIds' => ['12345678901']], '(FR)?[0-9A-Z]{2}[0-9]{9}');
        $this->assertNoIntraCommunitySupply($this->render(ZugferdRenderer::TYPE, $taxFreeOrderId), 'Z');
    }

    private function renderEmbeddedXml(string $documentType, string $orderId, string $invoiceId): string
    {
        return ZugferdDocumentPdfReader::getXmlFromContent($this->render($documentType, $orderId, $invoiceId, fileType: FileTypes::PDF));
    }
}
