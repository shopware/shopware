<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\DocumentV2\Config;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\DocumentV2\Config\DocumentNumberGenerator;
use Shopware\Core\Checkout\DocumentV2\DocumentCollection;
use Shopware\Core\Checkout\DocumentV2\DocumentFormat;
use Shopware\Core\Checkout\DocumentV2\DocumentType;
use Shopware\Core\Checkout\DocumentV2\Generation\DocumentGenerationRequest;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\TestOrder\TestOrderDocumentNumberGenerator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\NumberRange\ValueGenerator\NumberRangeValueGeneratorInterface;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(DocumentNumberGenerator::class)]
class DocumentNumberGeneratorTest extends TestCase
{
    #[DataProvider('generateProvider')]
    public function testGenerateUsesDocumentNumberRangeTypeAndOrderSalesChannel(bool $preview): void
    {
        $context = Context::createDefaultContext();
        $salesChannelId = Uuid::randomHex();
        $documentNumber = 'document-number';

        $generationRequest = new DocumentGenerationRequest(
            orderId: Uuid::randomHex(),
            documentType: DocumentType::INVOICE,
            requestedFormats: [DocumentFormat::PDF],
        );

        $order = new OrderEntity();
        $order->setSalesChannelId($salesChannelId);

        $numberRangeValueGenerator = $this->createMock(NumberRangeValueGeneratorInterface::class);
        $numberRangeValueGenerator
            ->expects($this->once())
            ->method('getValue')
            ->with(
                DocumentNumberGenerator::NUMBER_RANGE_DOCUMENT_TYPE_PREFIX . DocumentType::INVOICE->value,
                $context,
                $salesChannelId,
                $preview,
            )
            ->willReturn($documentNumber);

        $testOrderDocumentNumberGenerator = $this->createMock(TestOrderDocumentNumberGenerator::class);
        $testOrderDocumentNumberGenerator->expects($this->never())->method('generate');

        $generator = new DocumentNumberGenerator($numberRangeValueGenerator, $testOrderDocumentNumberGenerator);

        static::assertSame($documentNumber, $generator->generate($generationRequest, $order, $context, $preview));
    }

    public function testTestOrderGetsANumberFromItsOrderNumberWithoutClaimingANumberRangeValue(): void
    {
        $generationRequest = new DocumentGenerationRequest(
            orderId: Uuid::randomHex(),
            documentType: DocumentType::INVOICE,
            requestedFormats: [DocumentFormat::PDF],
        );

        $order = new OrderEntity();
        $order->setId($generationRequest->orderId);
        $order->setSalesChannelId(Uuid::randomHex());
        $order->setOrderNumber('10001');
        $order->setIsTest(true);

        $numberRangeValueGenerator = $this->createMock(NumberRangeValueGeneratorInterface::class);
        $numberRangeValueGenerator->expects($this->never())->method('getValue');

        $generator = new DocumentNumberGenerator(
            $numberRangeValueGenerator,
            new TestOrderDocumentNumberGenerator(new StaticEntityRepository([new DocumentCollection()])),
        );

        static::assertSame('TEST-10001', $generator->generate($generationRequest, $order, Context::createDefaultContext()));
    }

    /**
     * @return iterable<string, array{preview: bool}>
     */
    public static function generateProvider(): iterable
    {
        yield 'claim document number for persisted generation' => ['preview' => false];
        yield 'preview document number without claiming it' => ['preview' => true];
    }
}
