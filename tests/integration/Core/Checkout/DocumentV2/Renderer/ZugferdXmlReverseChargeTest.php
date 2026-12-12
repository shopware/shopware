<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\DocumentV2\Renderer;

use horstoeko\zugferd\ZugferdDocumentPdfReader;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\DocumentV2\DocumentFormat;
use Shopware\Core\Checkout\DocumentV2\DocumentType;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Integration\Traits\SnapshotTesting;
use Shopware\Tests\Integration\Core\Checkout\Document\IntraCommunitySupplyTrait;

/**
 * The ZUGFeRD XML of the DocumentV2 pipeline states reverse charge with VAT category AE for a tax-free order
 * whose products are all digital.
 *
 * @internal
 */
#[Package('after-sales')]
class ZugferdXmlReverseChargeTest extends TestCase
{
    use IntraCommunitySupplyTrait;
    use SnapshotTesting;

    private const E_INVOICE_FORMATS = [DocumentFormat::ZUGFERD_XML, DocumentFormat::ZUGFERD_EMBEDDED_PDF];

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

        $invoiceId = $this->generateDocument(DocumentType::INVOICE, $orderId, null, self::E_INVOICE_FORMATS);
        $invoice = $this->getFileContent($invoiceId, DocumentFormat::ZUGFERD_XML);
        $this->assertReverseCharge($invoice, '100.00');
        static::assertStringNotContainsString('VATEX-EU-IC', $invoice);
        $this->assertTotals($invoice, '100.00');
        $this->assertXsdValid($invoice);
        $this->assertSnapshot(DocumentType::INVOICE->value . '_reverse_charge', [['type' => self::TYPE_XML, 'actual' => $invoice]]);
        $this->assertEmbeddedReverseCharge($invoiceId, '100.00');

        $cancellationInvoiceId = $this->generateDocument(DocumentType::CANCELLATION_INVOICE, $orderId, $invoiceId, self::E_INVOICE_FORMATS);
        $cancellationInvoice = $this->getFileContent($cancellationInvoiceId, DocumentFormat::ZUGFERD_XML);
        $this->assertReverseCharge($cancellationInvoice, '-100.00');
        $this->assertTotals($cancellationInvoice, '-100.00');
        $this->assertXsdValid($cancellationInvoice);
        $this->assertSnapshot(DocumentType::CANCELLATION_INVOICE->value . '_reverse_charge', [['type' => self::TYPE_XML, 'actual' => $cancellationInvoice]]);
        $this->assertEmbeddedReverseCharge($cancellationInvoiceId, '-100.00');

        $this->addCreditItemToOrder($orderId);
        // The documents above memoized this order's decision, which would hide a credit note that decides on its narrowed order
        $this->resetIntraCommunityDecision();
        $creditNoteId = $this->generateDocument(DocumentType::CREDIT_NOTE, $orderId, $invoiceId, self::E_INVOICE_FORMATS);
        $creditNote = $this->getFileContent($creditNoteId, DocumentFormat::ZUGFERD_XML);
        static::assertSame(['credit'], self::values($creditNote, '//ram:IncludedSupplyChainTradeLineItem//ram:Name'));
        $this->assertReverseCharge($creditNote, '10.00');
        $this->assertXsdValid($creditNote);
        $this->assertSnapshot(DocumentType::CREDIT_NOTE->value . '_reverse_charge', [['type' => self::TYPE_XML, 'actual' => $creditNote]]);
        $this->assertEmbeddedReverseCharge($creditNoteId, '10.00');
    }

    public function testTheExemptionFollowsTheProductsOfTheOrder(): void
    {
        $xml = $this->generate(DocumentType::INVOICE, $this->placeReverseChargeOrderWithDelivery());
        $this->assertReverseCharge($xml, '90.00');
        static::assertStringNotContainsString('VATEX-EU-IC', $xml);

        $mixedOrderId = $this->placeMixedOrder();
        $xml = $this->generate(DocumentType::INVOICE, $mixedOrderId, documentNumber: '1001');
        $this->assertCategory($xml, 'K', '0.00');
        $this->assertExemptBreakdown($xml, '210.00');
        $this->assertVatIds($xml, self::FOREIGN_VAT_ID);
        $this->assertDeliverTo($xml, $mixedOrderId);
    }

    public function testAnOrderWithoutReverseChargeKeepsTheRateBasedCategory(): void
    {
        $taxedOrderId = $this->placeOrderWithoutReverseCharge(['shippingCountry' => 'CH', 'vatIds' => []]);
        $this->assertNoIntraCommunitySupply($this->generate(DocumentType::INVOICE, $taxedOrderId), 'S', '20.00');

        $orderId = $this->placeReverseChargeOrder();
        $this->changeDocumentConfig('invoice', ['vatId' => '']);
        $this->assertNoIntraCommunitySupply($this->generate(DocumentType::INVOICE, $orderId, documentNumber: '1001'), 'Z');
    }

    private function assertEmbeddedReverseCharge(string $documentId, string $taxableAmount): void
    {
        $xml = ZugferdDocumentPdfReader::getXmlFromContent($this->getFileContent($documentId, DocumentFormat::ZUGFERD_EMBEDDED_PDF));

        $this->assertReverseCharge($xml, $taxableAmount);
    }
}
