<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Document\Renderer;

use horstoeko\zugferd\ZugferdDocumentPdfReader;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Document\FileGenerator\FileTypes;
use Shopware\Core\Checkout\Document\Renderer\ZugferdCancellationInvoiceRenderer;
use Shopware\Core\Checkout\Document\Renderer\ZugferdCreditNoteRenderer;
use Shopware\Core\Checkout\Document\Renderer\ZugferdEmbeddedRenderer;
use Shopware\Core\Checkout\Document\Renderer\ZugferdRenderer;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Integration\Traits\SnapshotTesting;
use Shopware\Core\Test\TestDefaults;
use Shopware\Tests\Integration\Core\Checkout\Document\IntraCommunitySupplyTrait;

/**
 * The ZUGFeRD XML of the legacy document pipeline states an intra-community delivery with VAT category K.
 *
 * @internal
 */
#[Package('after-sales')]
class ZugferdIntraCommunitySupplyTest extends TestCase
{
    use IntraCommunitySupplyTrait;
    use SnapshotTesting;

    protected function setUp(): void
    {
        $this->setUpIntraCommunitySupply();
    }

    public function testTheIntraCommunitySupplyIsStatedOnEveryDocument(): void
    {
        // The snapshots were taken with the label off, so they also prove that the label does not change the XML
        foreach (['invoice', 'storno', 'credit_note'] as $configType) {
            $this->changeDocumentConfig($configType, ['displayAdditionalNoteDelivery' => true]);
        }
        $orderId = $this->placeOrder();
        $invoiceId = $this->createInvoice($orderId);

        $invoice = $this->render(ZugferdRenderer::TYPE, $orderId, $invoiceId);
        foreach ([
            '//ram:IncludedSupplyChainTradeLineItem//ram:ApplicableTradeTax',
            '//ram:SpecifiedTradeAllowanceCharge[ram:ChargeIndicator/udt:Indicator="true"]/ram:CategoryTradeTax',
            '//ram:SpecifiedTradeAllowanceCharge[ram:ChargeIndicator/udt:Indicator="false"]/ram:CategoryTradeTax',
        ] as $position) {
            static::assertSame(['K'], self::values($invoice, $position . '/ram:CategoryCode'), $position);
            static::assertSame(['0.00'], self::values($invoice, $position . '/ram:RateApplicablePercent'), $position);
        }
        $this->assertIntraCommunitySupply($invoice, $orderId, '100.00');
        $this->assertAmounts($invoice, '100.00');
        $this->assertXsdValid($invoice);
        $this->assertSnapshot('zugferd_invoice_intra_community_supply', [['type' => self::TYPE_XML, 'actual' => $invoice]]);

        $embeddedInvoice = ZugferdDocumentPdfReader::getXmlFromContent($this->render(ZugferdEmbeddedRenderer::TYPE, $orderId, fileType: FileTypes::PDF));
        $this->assertIntraCommunitySupply($embeddedInvoice, $orderId, '100.00');
        $this->assertAmounts($embeddedInvoice, '100.00');

        $cancellationInvoice = $this->render(ZugferdCancellationInvoiceRenderer::TYPE, $orderId, $invoiceId);
        $this->assertIntraCommunitySupply($cancellationInvoice, $orderId, '-100.00');
        $this->assertAmounts($cancellationInvoice, '-100.00');
        $this->assertXsdValid($cancellationInvoice);
        $this->assertSnapshot('zugferd_cancellation_invoice_intra_community_supply', [['type' => self::TYPE_XML, 'actual' => $cancellationInvoice]]);

        $this->addCreditItemToOrder($orderId);
        $creditNote = $this->render(ZugferdCreditNoteRenderer::TYPE, $orderId, $invoiceId);
        static::assertSame(['credit'], self::values($creditNote, '//ram:IncludedSupplyChainTradeLineItem//ram:Name'));
        $this->assertIntraCommunitySupply($creditNote, $orderId, '10.00');
        $this->assertXsdValid($creditNote);
        $this->assertSnapshot('zugferd_credit_note_intra_community_supply', [['type' => self::TYPE_XML, 'actual' => $creditNote]]);

        static::getContainer()->get('customer.repository')->update([[
            'id' => $this->customerId,
            'vatIds' => [self::SELLER_VAT_ID],
            'defaultShippingAddressId' => $this->addressIds['DE'],
        ]], $this->context);

        $this->assertIntraCommunitySupply($this->render(ZugferdRenderer::TYPE, $orderId), $orderId, '90.00');

        // Each document type and sales channel reads its own seller VAT ID
        $otherOrderId = $this->placeOrder();
        static::getContainer()->get('order.repository')->update([
            ['id' => $otherOrderId, 'salesChannelId' => $this->createSalesChannelWithoutVatId()],
        ], $this->context);
        $this->changeDocumentConfig('credit_note', ['vatId' => '']);

        $this->assertCategory($this->render(ZugferdRenderer::TYPE, $orderId), 'K', '0.00');
        $this->assertNoIntraCommunitySupply($this->render(ZugferdRenderer::TYPE, $otherOrderId), 'Z');
        $this->assertNoIntraCommunitySupply($this->render(ZugferdCreditNoteRenderer::TYPE, $orderId, $invoiceId), 'Z');

        $this->changeDocumentConfig('invoice', ['vatId' => '']);
        $this->assertNoIntraCommunitySupply($this->render(ZugferdRenderer::TYPE, $orderId), 'Z');
    }

    private function assertAmounts(string $xml, string $total): void
    {
        $this->assertTotals($xml, $total);
        static::assertSame(['10.00'], self::values($xml, self::SUMMATION . 'ram:ChargeTotalAmount'));
        static::assertSame(['10.00'], self::values($xml, self::SUMMATION . 'ram:AllowanceTotalAmount'));
    }

    private function createSalesChannelWithoutVatId(): string
    {
        $salesChannelId = Uuid::randomHex();

        static::getContainer()->get('sales_channel.repository')->create([[
            'id' => $salesChannelId,
            'typeId' => Defaults::SALES_CHANNEL_TYPE_API,
            'name' => 'Second sales channel',
            'accessKey' => 'SWSC' . Uuid::randomHex(),
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'languages' => [['id' => Defaults::LANGUAGE_SYSTEM]],
            'currencyId' => Defaults::CURRENCY,
            'currencies' => [['id' => Defaults::CURRENCY]],
            'paymentMethodId' => $this->getValidPaymentMethodId(),
            'shippingMethodId' => $this->shippingMethodId,
            'navigationCategoryId' => $this->getValidCategoryId(),
            'countryId' => $this->getCountryId('DE'),
            'customerGroupId' => TestDefaults::FALLBACK_CUSTOMER_GROUP,
        ]], $this->context);

        $this->changeDocumentConfig('invoice', ['vatId' => ''], $salesChannelId);

        return $salesChannelId;
    }
}
