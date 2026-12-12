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
 * The DocumentV2 pipeline states reverse charge for a tax-free order whose products are all digital: VAT category AE
 * in the ZUGFeRD XML and the note in the HTML.
 *
 * @internal
 */
#[Package('after-sales')]
class ZugferdXmlReverseChargeTest extends TestCase
{
    use IntraCommunitySupplyTrait;
    use SnapshotTesting;

    private const FORMATS = [DocumentFormat::ZUGFERD_XML, DocumentFormat::ZUGFERD_EMBEDDED_PDF, DocumentFormat::HTML];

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

        $invoiceId = $this->generateDocument(DocumentType::INVOICE, $orderId, null, self::FORMATS);
        $invoice = $this->getFileContent($invoiceId, DocumentFormat::ZUGFERD_XML);
        $this->assertReverseCharge($invoice, '100.00');
        static::assertStringNotContainsString('VATEX-EU-IC', $invoice);
        $this->assertTotals($invoice, '100.00');
        $this->assertXsdValid($invoice);
        $this->assertSnapshot(DocumentType::INVOICE->value . '_reverse_charge', [['type' => self::TYPE_XML, 'actual' => $invoice]]);
        $this->assertEmbeddedReverseCharge($invoiceId, '100.00');
        $this->assertReverseChargeNote($invoiceId);

        $cancellationInvoiceId = $this->generateDocument(DocumentType::CANCELLATION_INVOICE, $orderId, $invoiceId, self::FORMATS);
        $cancellationInvoice = $this->getFileContent($cancellationInvoiceId, DocumentFormat::ZUGFERD_XML);
        $this->assertReverseCharge($cancellationInvoice, '-100.00');
        $this->assertTotals($cancellationInvoice, '-100.00');
        $this->assertXsdValid($cancellationInvoice);
        $this->assertSnapshot(DocumentType::CANCELLATION_INVOICE->value . '_reverse_charge', [['type' => self::TYPE_XML, 'actual' => $cancellationInvoice]]);
        $this->assertEmbeddedReverseCharge($cancellationInvoiceId, '-100.00');
        $this->assertReverseChargeNote($cancellationInvoiceId);

        $this->addCreditItemToOrder($orderId);
        // The documents above memoized this order's decision, which would hide a credit note that decides on its narrowed order
        $this->resetIntraCommunityDecision();
        $creditNoteId = $this->generateDocument(DocumentType::CREDIT_NOTE, $orderId, $invoiceId, self::FORMATS);
        $creditNote = $this->getFileContent($creditNoteId, DocumentFormat::ZUGFERD_XML);
        static::assertSame(['credit'], self::values($creditNote, '//ram:IncludedSupplyChainTradeLineItem//ram:Name'));
        $this->assertReverseCharge($creditNote, '10.00');
        $this->assertXsdValid($creditNote);
        $this->assertSnapshot(DocumentType::CREDIT_NOTE->value . '_reverse_charge', [['type' => self::TYPE_XML, 'actual' => $creditNote]]);
        $this->assertEmbeddedReverseCharge($creditNoteId, '10.00');
        $this->assertReverseChargeNote($creditNoteId);
    }

    public function testTheExemptionFollowsTheProductsOfTheOrder(): void
    {
        $this->changeDocumentConfig('invoice', ['displayAdditionalNoteDelivery' => true]);
        $xml = $this->generate(DocumentType::INVOICE, $this->placeReverseChargeOrderWithDelivery());
        $this->assertReverseCharge($xml, '90.00');
        static::assertStringNotContainsString('VATEX-EU-IC', $xml);

        $mixedOrderId = $this->placeMixedOrder();
        $mixedInvoiceId = $this->generateDocument(DocumentType::INVOICE, $mixedOrderId, null, [DocumentFormat::ZUGFERD_XML, DocumentFormat::HTML], '1001');
        $xml = $this->getFileContent($mixedInvoiceId, DocumentFormat::ZUGFERD_XML);
        $this->assertCategory($xml, 'K', '0.00');
        $this->assertExemptBreakdown($xml, '210.00');
        $this->assertVatIds($xml, self::FOREIGN_VAT_ID);
        $this->assertDeliverTo($xml, $mixedOrderId);
        $html = $this->getFileContent($mixedInvoiceId, DocumentFormat::HTML);
        static::assertStringContainsString('Intra-community delivery (EU)', $html);
        static::assertStringNotContainsString('Reverse charge', $html);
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

    private function assertReverseChargeNote(string $documentId): void
    {
        $html = $this->getFileContent($documentId, DocumentFormat::HTML);
        static::assertStringContainsString('Reverse charge', $html);
        static::assertStringContainsString('VAT Reg.No: ' . self::FOREIGN_VAT_ID, $html);
    }
}
