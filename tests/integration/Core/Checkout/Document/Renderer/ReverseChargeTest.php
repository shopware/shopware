<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Document\Renderer;

use horstoeko\zugferd\ZugferdDocumentPdfReader;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Extension\ResolveDispatchCountryExtension;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\IntraCommunityTaxResolver;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Document\FileGenerator\FileTypes;
use Shopware\Core\Checkout\Document\Renderer\CreditNoteRenderer;
use Shopware\Core\Checkout\Document\Renderer\InvoiceRenderer;
use Shopware\Core\Checkout\Document\Renderer\OrderDocumentCriteriaFactory;
use Shopware\Core\Checkout\Document\Renderer\StornoRenderer;
use Shopware\Core\Checkout\Document\Renderer\ZugferdCancellationInvoiceRenderer;
use Shopware\Core\Checkout\Document\Renderer\ZugferdCreditNoteRenderer;
use Shopware\Core\Checkout\Document\Renderer\ZugferdEmbeddedCancellationInvoiceRenderer;
use Shopware\Core\Checkout\Document\Renderer\ZugferdEmbeddedCreditNoteRenderer;
use Shopware\Core\Checkout\Document\Renderer\ZugferdRenderer;
use Shopware\Core\Checkout\Document\Service\HtmlRenderer;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Integration\Traits\SnapshotTesting;
use Shopware\Tests\Integration\Core\Checkout\Document\IntraCommunitySupplyTrait;

/**
 * The legacy document pipeline states reverse charge for a tax-free order whose products are all digital: VAT
 * category AE in the ZUGFeRD XML, and the note with the customer's VAT ID instead of the intra-community delivery
 * note in the HTML.
 *
 * @internal
 */
#[Package('after-sales')]
class ReverseChargeTest extends TestCase
{
    use IntraCommunitySupplyTrait;
    use SnapshotTesting;

    private const REVERSE_CHARGE = 'Reverse charge';

    private const INTRA_COMMUNITY_NOTE = 'Intra-community delivery (EU)';

    private const VAT_ID_LINE = 'VAT Reg.No: ' . self::FOREIGN_VAT_ID;

    private const LABEL_ON = ['displayAdditionalNoteDelivery' => true, 'displayCustomerVatId' => false, 'fileTypes' => [HtmlRenderer::FILE_EXTENSION]];

    private const LABEL_OFF = ['displayAdditionalNoteDelivery' => false, 'displayCustomerVatId' => false, 'fileTypes' => [HtmlRenderer::FILE_EXTENSION]];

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

        $invoice = $this->renderHtml(InvoiceRenderer::TYPE, $orderId);
        static::assertSame(1, substr_count($invoice, self::REVERSE_CHARGE));
        static::assertStringContainsString(self::VAT_ID_LINE, $invoice);
        static::assertStringNotContainsString(self::INTRA_COMMUNITY_NOTE, $invoice);

        $invoiceWithoutLabel = $this->render(InvoiceRenderer::TYPE, $orderId, config: self::LABEL_OFF, fileType: HtmlRenderer::FILE_EXTENSION);
        static::assertStringNotContainsString(self::REVERSE_CHARGE, $invoiceWithoutLabel);
        static::assertStringNotContainsString(self::FOREIGN_VAT_ID, $invoiceWithoutLabel);

        $cancellationInvoice = $this->render(ZugferdCancellationInvoiceRenderer::TYPE, $orderId, $invoiceId);
        $this->assertReverseCharge($cancellationInvoice, '-100.00');
        $this->assertTotals($cancellationInvoice, '-100.00');
        $this->assertXsdValid($cancellationInvoice);
        $this->assertSnapshot('zugferd_cancellation_invoice_reverse_charge', [['type' => self::TYPE_XML, 'actual' => $cancellationInvoice]]);
        $this->assertReverseCharge($this->renderEmbeddedXml(ZugferdEmbeddedCancellationInvoiceRenderer::TYPE, $orderId, $invoiceId), '-100.00');
        $this->assertReverseChargeNote($this->renderHtml(StornoRenderer::TYPE, $orderId, $invoiceId));

        $this->addCreditItemToOrder($orderId);
        // The renders above memoized this order's decision, which would hide a credit note that decides on its narrowed order
        $this->resetIntraCommunityDecision();
        $creditNote = $this->render(ZugferdCreditNoteRenderer::TYPE, $orderId, $invoiceId);
        static::assertSame(['credit'], self::values($creditNote, '//ram:IncludedSupplyChainTradeLineItem//ram:Name'));
        $this->assertReverseCharge($creditNote, '10.00');
        $this->assertXsdValid($creditNote);
        $this->assertSnapshot('zugferd_credit_note_reverse_charge', [['type' => self::TYPE_XML, 'actual' => $creditNote]]);
        $this->assertReverseCharge($this->renderEmbeddedXml(ZugferdEmbeddedCreditNoteRenderer::TYPE, $orderId, $invoiceId), '10.00');
        $this->assertReverseChargeNote($this->renderHtml(CreditNoteRenderer::TYPE, $orderId, $invoiceId));

        static::getContainer()->get('customer.repository')->update([[
            'id' => $this->customerId,
            'vatIds' => [self::SELLER_VAT_ID],
            'defaultBillingAddressId' => $this->addressIds['DE'],
        ]], $this->context);

        $this->assertReverseCharge($this->render(ZugferdRenderer::TYPE, $orderId), '90.00');
        $this->assertReverseChargeNote($this->renderHtml(InvoiceRenderer::TYPE, $orderId));
    }

    public function testTheExemptionFollowsTheProductsTheLanguageAndTheDispatchCountry(): void
    {
        $digitalOrderId = $this->placeReverseChargeOrderWithDelivery();
        $xml = $this->render(ZugferdRenderer::TYPE, $digitalOrderId);

        $allowance = '//ram:SpecifiedTradeAllowanceCharge[ram:ChargeIndicator/udt:Indicator="false"]/ram:CategoryTradeTax';
        static::assertSame(['AE'], self::values($xml, $allowance . '/ram:CategoryCode'));
        $this->assertReverseCharge($xml, '90.00');
        static::assertStringNotContainsString('VATEX-EU-IC', $xml);
        static::assertSame([$this->getShippingDateLatest($digitalOrderId)], self::values($xml, '//ram:ActualDeliverySupplyChainEvent//udt:DateTimeString'));
        $invoice = $this->renderHtml(InvoiceRenderer::TYPE, $digitalOrderId);
        $this->assertReverseChargeNote($invoice);
        static::assertStringNotContainsString(self::INTRA_COMMUNITY_NOTE, $invoice);

        $mixedOrderId = $this->placeMixedOrder();
        $xml = $this->render(ZugferdRenderer::TYPE, $mixedOrderId);

        $this->assertCategory($xml, 'K', '0.00');
        $this->assertExemptBreakdown($xml, '210.00');
        $this->assertVatIds($xml, self::FOREIGN_VAT_ID);
        $this->assertDeliverTo($xml, $mixedOrderId);
        $invoice = $this->renderHtml(InvoiceRenderer::TYPE, $mixedOrderId);
        static::assertStringContainsString(self::INTRA_COMMUNITY_NOTE, $invoice);
        static::assertStringNotContainsString(self::REVERSE_CHARGE, $invoice);

        $germanOrderId = $this->placeReverseChargeOrder($this->getDeDeLanguageId());
        $invoice = $this->renderHtml(InvoiceRenderer::TYPE, $germanOrderId);
        static::assertStringContainsString('Steuerschuldnerschaft des Leistungsempfängers', $invoice);
        static::assertStringContainsString('USt-IdNr.: ' . self::FOREIGN_VAT_ID, $invoice);
        static::assertStringNotContainsString('Innergemeinschaftliche Lieferung (EU)', $invoice);

        $resolver = static::getContainer()->get(IntraCommunityTaxResolver::class);
        static::assertFalse($resolver->isIntraCommunityDelivery($this->loadOrder($germanOrderId)));
        static::assertFalse($resolver->isIntraCommunityDelivery($this->loadOrder($digitalOrderId)));
        static::assertTrue($resolver->isIntraCommunityDelivery($this->loadOrder($mixedOrderId)));

        // Hooks stay registered for the rest of the test, so this one comes last
        $franceId = $this->getCountryId('FR');
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            ResolveDispatchCountryExtension::onPre(),
            static function (ResolveDispatchCountryExtension $extension) use ($franceId): void {
                $extension->result = $franceId;
                $extension->stopPropagation();
            }
        );
        $invoice = $this->renderHtml(InvoiceRenderer::TYPE, $germanOrderId);
        static::assertStringNotContainsString('Steuerschuldnerschaft des Leistungsempfängers', $invoice);
        static::assertStringNotContainsString(self::REVERSE_CHARGE, $invoice);
    }

    public function testAnOrderWithoutReverseChargeKeepsTheRateBasedCategoryAndGetsNoNote(): void
    {
        $billingRateOrderId = $this->placeOrderWithoutReverseCharge(['shippingCountry' => 'CH', 'vatIds' => []]);
        $this->assertNoIntraCommunitySupply($this->render(ZugferdRenderer::TYPE, $billingRateOrderId), 'S', '20.00');
        $this->assertNoNote($billingRateOrderId, 'order B, taxed with the rate of the billing country');

        $sellerRateOrderId = $this->placeOrderWithoutReverseCharge(['shippingCountry' => 'CH', 'vatIds' => [self::SELLER_VAT_ID]]);
        $this->assertNoIntraCommunitySupply($this->render(ZugferdRenderer::TYPE, $sellerRateOrderId), 'S');
        $this->assertNoNote($sellerRateOrderId, 'order C, taxed with the rate of the seller country');

        // The default French pattern requires the country code since 6.6, the one shipped before did not
        $taxFreeOrderId = $this->placeOrderWithoutReverseCharge(['shippingCountry' => 'DE', 'vatIds' => ['12345678901']], '(FR)?[0-9A-Z]{2}[0-9]{9}');
        $this->assertNoIntraCommunitySupply($this->render(ZugferdRenderer::TYPE, $taxFreeOrderId), 'Z');

        $thirdCountryOrderId = $this->placeOrderWithoutReverseCharge(['billingCountry' => 'CH', 'shippingCountry' => 'DE', 'vatIds' => [self::FOREIGN_VAT_ID]]);
        $this->assertNoNote($thirdCountryOrderId, 'order D, billed to a third country, tax-free');

        $privateOrderId = $this->placeOrderWithoutReverseCharge(['vatIds' => [], 'accountType' => CustomerEntity::ACCOUNT_TYPE_PRIVATE]);
        static::assertSame(CartPrice::TAX_STATE_FREE, $this->getOrderTaxStatus($privateOrderId));
        $this->assertNoNote($privateOrderId, 'tax-free order of a private customer');
    }

    private function assertReverseChargeNote(string $document): void
    {
        static::assertStringContainsString(self::REVERSE_CHARGE, $document);
        static::assertStringContainsString(self::VAT_ID_LINE, $document);
    }

    private function assertNoNote(string $orderId, string $order): void
    {
        $invoice = $this->renderHtml(InvoiceRenderer::TYPE, $orderId);
        static::assertStringNotContainsString(self::REVERSE_CHARGE, $invoice, $order);
        static::assertStringNotContainsString(self::INTRA_COMMUNITY_NOTE, $invoice, $order);
    }

    private function renderHtml(string $documentType, string $orderId, ?string $invoiceId = null): string
    {
        return $this->render($documentType, $orderId, $invoiceId, self::LABEL_ON, HtmlRenderer::FILE_EXTENSION);
    }

    private function renderEmbeddedXml(string $documentType, string $orderId, string $invoiceId): string
    {
        return ZugferdDocumentPdfReader::getXmlFromContent($this->render($documentType, $orderId, $invoiceId, fileType: FileTypes::PDF));
    }

    private function loadOrder(string $orderId): OrderEntity
    {
        /** @var EntityRepository<OrderCollection> $orderRepository */
        $orderRepository = static::getContainer()->get('order.repository');

        $order = $orderRepository->search(OrderDocumentCriteriaFactory::create([$orderId]), $this->context)->getEntities()->first();
        static::assertNotNull($order);

        return $order;
    }
}
