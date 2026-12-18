<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\DocumentV2\Renderer;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\DocumentV2\DocumentFormat;
use Shopware\Core\Checkout\DocumentV2\DocumentType;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Integration\Traits\SnapshotTesting;
use Shopware\Tests\Integration\Core\Checkout\Document\IntraCommunitySupplyTrait;

/**
 * The ZUGFeRD XML of the DocumentV2 pipeline states an intra-community delivery with VAT category K.
 *
 * @internal
 */
#[Package('after-sales')]
class ZugferdXmlIntraCommunitySupplyTest extends TestCase
{
    use IntraCommunitySupplyTrait;
    use SnapshotTesting;

    protected function setUp(): void
    {
        $this->setUpIntraCommunitySupply();
    }

    public function testTheIntraCommunitySupplyIsStatedOnEveryDocument(): void
    {
        $orderId = $this->placeOrder();

        $invoiceId = $this->generateDocument(DocumentType::INVOICE, $orderId, null, [DocumentFormat::ZUGFERD_XML]);
        $invoice = $this->getFileContent($invoiceId, DocumentFormat::ZUGFERD_XML);
        foreach ([
            '//ram:IncludedSupplyChainTradeLineItem//ram:ApplicableTradeTax',
            '//ram:SpecifiedTradeAllowanceCharge[ram:ChargeIndicator/udt:Indicator="true"]/ram:CategoryTradeTax',
            '//ram:SpecifiedTradeAllowanceCharge[ram:ChargeIndicator/udt:Indicator="false"]/ram:CategoryTradeTax',
        ] as $position) {
            static::assertSame(['K'], self::values($invoice, $position . '/ram:CategoryCode'), $position);
            static::assertSame(['0.00'], self::values($invoice, $position . '/ram:RateApplicablePercent'), $position);
        }
        $this->assertIntraCommunitySupply($invoice, $orderId, '100.00');
        $this->assertTotals($invoice, '100.00');
        static::assertSame(['10.00'], self::values($invoice, self::SUMMATION . 'ram:ChargeTotalAmount'));
        static::assertSame(['10.00'], self::values($invoice, self::SUMMATION . 'ram:AllowanceTotalAmount'));
        $this->assertXsdValid($invoice);
        $this->assertSnapshot(DocumentType::INVOICE->value . '_intra_community_supply', [['type' => self::TYPE_XML, 'actual' => $invoice]]);

        $cancellationInvoice = $this->generate(DocumentType::CANCELLATION_INVOICE, $orderId, $invoiceId);
        $this->assertIntraCommunitySupply($cancellationInvoice, $orderId, '-100.00');
        static::assertSame(['-100.00'], self::values($cancellationInvoice, self::SUMMATION . 'ram:GrandTotalAmount'));
        $this->assertXsdValid($cancellationInvoice);
        $this->assertSnapshot(DocumentType::CANCELLATION_INVOICE->value . '_intra_community_supply', [['type' => self::TYPE_XML, 'actual' => $cancellationInvoice]]);

        $this->addCreditItemToOrder($orderId);
        $creditNote = $this->generate(DocumentType::CREDIT_NOTE, $orderId, $invoiceId);
        static::assertSame(['credit'], self::values($creditNote, '//ram:IncludedSupplyChainTradeLineItem//ram:Name'));
        $this->assertIntraCommunitySupply($creditNote, $orderId, '10.00');
        $this->assertXsdValid($creditNote);
        $this->assertSnapshot(DocumentType::CREDIT_NOTE->value . '_intra_community_supply', [['type' => self::TYPE_XML, 'actual' => $creditNote]]);
    }
}
