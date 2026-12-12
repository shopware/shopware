<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Document\Renderer;

use horstoeko\zugferd\ZugferdDocumentPdfReader;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Extension\ResolveDispatchCountryExtension;
use Shopware\Core\Checkout\Cart\Extension\ResolveVatIdsExtension;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Document\FileGenerator\FileTypes;
use Shopware\Core\Checkout\Document\Renderer\ZugferdCancellationInvoiceRenderer;
use Shopware\Core\Checkout\Document\Renderer\ZugferdCreditNoteRenderer;
use Shopware\Core\Checkout\Document\Renderer\ZugferdEmbeddedRenderer;
use Shopware\Core\Checkout\Document\Renderer\ZugferdRenderer;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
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
    }

    public function testEachDocumentTypeAndSalesChannelReadsItsOwnVatIdSetting(): void
    {
        $orderId = $this->placeOrder();
        $invoiceId = $this->createInvoice($orderId);
        $otherOrderId = $this->placeOrder();
        static::getContainer()->get('order.repository')->update([
            ['id' => $otherOrderId, 'salesChannelId' => $this->createSalesChannelWithoutVatId()],
        ], $this->context);
        $this->changeDocumentConfig('credit_note', ['vatId' => '']);

        $this->assertCategory($this->render(ZugferdRenderer::TYPE, $orderId), 'K', '0.00');
        $this->assertNoIntraCommunitySupply($this->render(ZugferdRenderer::TYPE, $otherOrderId), 'Z');

        $this->addCreditItemToOrder($orderId);
        $this->assertNoIntraCommunitySupply($this->render(ZugferdCreditNoteRenderer::TYPE, $orderId, $invoiceId), 'Z');

        $this->changeDocumentConfig('invoice', ['vatId' => '']);
        $this->assertNoIntraCommunitySupply($this->render(ZugferdRenderer::TYPE, $orderId), 'Z');
    }

    public function testTheExemptionFollowsTheVatIdsAndTheDispatchCountryOfTheOrder(): void
    {
        $this->changeFrenchVatIdCheck(false);
        $xml = $this->render(ZugferdRenderer::TYPE, $this->placeOrder(vatIds: ['fr12345678901']));
        $this->assertCategory($xml, 'K', '0.00');
        static::assertSame([self::VAT_ID], self::values($xml, '//ram:BuyerTradeParty/ram:SpecifiedTaxRegistration/ram:ID'));

        $this->changeFrenchVatIdCheck(true);
        // Hooks stay registered for the rest of the test, so they come last
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            ResolveVatIdsExtension::onPre(),
            static function (ResolveVatIdsExtension $extension): void {
                $extension->result = [self::VAT_ID];
                $extension->stopPropagation();
            }
        );
        $orderId = $this->placeOrder(vatIds: [self::SELLER_VAT_ID, self::VAT_ID]);
        static::assertSame(CartPrice::TAX_STATE_FREE, $this->getOrderTaxStatus($orderId));
        $xml = $this->render(ZugferdRenderer::TYPE, $orderId);
        $this->assertCategory($xml, 'K', '0.00');
        static::assertSame([self::VAT_ID], self::values($xml, '//ram:BuyerTradeParty/ram:SpecifiedTaxRegistration/ram:ID'));

        $franceId = $this->getCountryId('FR');
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            ResolveDispatchCountryExtension::onPre(),
            static function (ResolveDispatchCountryExtension $extension) use ($franceId): void {
                $extension->result = $franceId;
                $extension->stopPropagation();
            }
        );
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
