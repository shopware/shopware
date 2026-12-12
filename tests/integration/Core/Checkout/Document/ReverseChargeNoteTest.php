<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Document;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Extension\ResolveDispatchCountryExtension;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\IntraCommunityTaxResolver;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Document\Renderer\CreditNoteRenderer;
use Shopware\Core\Checkout\Document\Renderer\InvoiceRenderer;
use Shopware\Core\Checkout\Document\Renderer\OrderDocumentCriteriaFactory;
use Shopware\Core\Checkout\Document\Renderer\StornoRenderer;
use Shopware\Core\Checkout\Document\Service\HtmlRenderer;
use Shopware\Core\Checkout\DocumentV2\DocumentFormat;
use Shopware\Core\Checkout\DocumentV2\DocumentType;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;

/**
 * Invoices, cancellation invoices and credit notes of a tax-free order whose products are all digital state
 * reverse charge and the customer's VAT ID instead of the intra-community delivery note.
 *
 * @internal
 */
#[Package('after-sales')]
class ReverseChargeNoteTest extends TestCase
{
    use IntraCommunitySupplyTrait;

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
        $orderId = $this->placeReverseChargeOrder();

        $invoice = $this->renderInvoice($orderId);
        static::assertSame(1, substr_count($invoice, self::REVERSE_CHARGE));
        static::assertStringContainsString(self::VAT_ID_LINE, $invoice);
        static::assertStringNotContainsString(self::INTRA_COMMUNITY_NOTE, $invoice);

        $invoiceWithoutLabel = $this->render(InvoiceRenderer::TYPE, $orderId, config: self::LABEL_OFF, fileType: HtmlRenderer::FILE_EXTENSION);
        static::assertStringNotContainsString(self::REVERSE_CHARGE, $invoiceWithoutLabel);
        static::assertStringNotContainsString(self::FOREIGN_VAT_ID, $invoiceWithoutLabel);

        $invoiceId = $this->createInvoice($orderId);
        $this->assertReverseChargeNote($this->render(StornoRenderer::TYPE, $orderId, $invoiceId, self::LABEL_ON, HtmlRenderer::FILE_EXTENSION));

        $this->addCreditItemToOrder($orderId);
        // The renders above memoized this order's decision, which would hide a credit note that decides on its narrowed order
        $this->resetIntraCommunityDecision();
        $this->assertReverseChargeNote($this->render(CreditNoteRenderer::TYPE, $orderId, $invoiceId, self::LABEL_ON, HtmlRenderer::FILE_EXTENSION));

        static::getContainer()->get('customer.repository')->update([[
            'id' => $this->customerId,
            'vatIds' => [self::SELLER_VAT_ID],
            'defaultBillingAddressId' => $this->addressIds['DE'],
        ]], $this->context);
        $this->assertReverseChargeNote($this->renderInvoice($orderId));
    }

    public function testTheNoteFollowsTheProductsTheLanguageAndTheDispatchCountry(): void
    {
        $digitalOrderWithDeliveryId = $this->placeReverseChargeOrderWithDelivery();
        $invoice = $this->renderInvoice($digitalOrderWithDeliveryId);
        $this->assertReverseChargeNote($invoice);
        static::assertStringNotContainsString(self::INTRA_COMMUNITY_NOTE, $invoice);

        $mixedOrderId = $this->placeMixedOrder();
        $invoice = $this->renderInvoice($mixedOrderId);
        static::assertStringContainsString(self::INTRA_COMMUNITY_NOTE, $invoice);
        static::assertStringNotContainsString(self::REVERSE_CHARGE, $invoice);

        $germanOrderId = $this->placeReverseChargeOrder($this->getDeDeLanguageId());
        $invoice = $this->renderInvoice($germanOrderId);
        static::assertStringContainsString('Steuerschuldnerschaft des Leistungsempfängers', $invoice);
        static::assertStringContainsString('USt-IdNr.: ' . self::FOREIGN_VAT_ID, $invoice);
        static::assertStringNotContainsString('Innergemeinschaftliche Lieferung (EU)', $invoice);

        $resolver = static::getContainer()->get(IntraCommunityTaxResolver::class);
        static::assertFalse($resolver->isIntraCommunityDelivery($this->loadOrder($germanOrderId)));
        static::assertFalse($resolver->isIntraCommunityDelivery($this->loadOrder($digitalOrderWithDeliveryId)));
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
        $invoice = $this->renderInvoice($germanOrderId);
        static::assertStringNotContainsString('Steuerschuldnerschaft des Leistungsempfängers', $invoice);
        static::assertStringNotContainsString(self::REVERSE_CHARGE, $invoice);
    }

    public function testAnOrderThatIsNoReverseChargeGetsNoNote(): void
    {
        foreach ([
            'order B, taxed with the rate of the billing country' => ['shippingCountry' => 'CH', 'vatIds' => []],
            'order C, taxed with the rate of the seller country' => ['shippingCountry' => 'CH', 'vatIds' => [self::SELLER_VAT_ID]],
            'order D, billed to a third country, tax-free' => ['billingCountry' => 'CH', 'shippingCountry' => 'DE', 'vatIds' => [self::FOREIGN_VAT_ID]],
        ] as $name => $order) {
            $invoice = $this->renderInvoice($this->placeOrderWithoutReverseCharge($order));
            static::assertStringNotContainsString(self::REVERSE_CHARGE, $invoice, $name);
            static::assertStringNotContainsString(self::INTRA_COMMUNITY_NOTE, $invoice, $name);
        }

        $privateOrderId = $this->placeOrderWithoutReverseCharge(['vatIds' => [], 'accountType' => CustomerEntity::ACCOUNT_TYPE_PRIVATE]);
        static::assertSame(CartPrice::TAX_STATE_FREE, $this->getOrderTaxStatus($privateOrderId));
        $invoice = $this->renderInvoice($privateOrderId);
        static::assertStringNotContainsString(self::REVERSE_CHARGE, $invoice);
        static::assertStringNotContainsString(self::INTRA_COMMUNITY_NOTE, $invoice);
    }

    public function testTheNewPipelineStatesReverseChargeOnEveryDocument(): void
    {
        foreach (['invoice', 'storno', 'credit_note'] as $documentType) {
            $this->changeDocumentConfig($documentType, self::LABEL_ON);
        }
        $orderId = $this->placeReverseChargeOrder();
        $invoiceId = $this->generateDocument(DocumentType::INVOICE, $orderId, null, [DocumentFormat::HTML]);

        $this->assertReverseChargeNote($this->getFileContent($invoiceId, DocumentFormat::HTML));
        $this->assertReverseChargeNote($this->generate(DocumentType::CANCELLATION_INVOICE, $orderId, $invoiceId, DocumentFormat::HTML));
        $this->addCreditItemToOrder($orderId);
        // The documents above memoized this order's decision, which would hide a credit note that decides on its narrowed order
        $this->resetIntraCommunityDecision();
        $this->assertReverseChargeNote($this->generate(DocumentType::CREDIT_NOTE, $orderId, $invoiceId, DocumentFormat::HTML));

        $invoice = $this->generate(DocumentType::INVOICE, $this->placeMixedOrder(), format: DocumentFormat::HTML, documentNumber: '1001');
        static::assertStringContainsString(self::INTRA_COMMUNITY_NOTE, $invoice);
        static::assertStringNotContainsString(self::REVERSE_CHARGE, $invoice);
    }

    private function assertReverseChargeNote(string $document): void
    {
        static::assertStringContainsString(self::REVERSE_CHARGE, $document);
        static::assertStringContainsString(self::VAT_ID_LINE, $document);
    }

    private function renderInvoice(string $orderId): string
    {
        return $this->render(InvoiceRenderer::TYPE, $orderId, config: self::LABEL_ON, fileType: HtmlRenderer::FILE_EXTENSION);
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
