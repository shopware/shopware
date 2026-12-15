<?php

declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Document\Renderer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\IntraCommunityTaxResolver;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Document\DocumentException;
use Shopware\Core\Checkout\Document\Renderer\CreditNoteRenderer;
use Shopware\Core\Checkout\Document\Renderer\DocumentRendererConfig;
use Shopware\Core\Checkout\Document\Service\DocumentConfigLoader;
use Shopware\Core\Checkout\Document\Service\DocumentFileRendererRegistry;
use Shopware\Core\Checkout\Document\Service\HtmlRenderer;
use Shopware\Core\Checkout\Document\Struct\DocumentGenerateOperation;
use Shopware\Core\Checkout\DocumentV2\DocumentCollection;
use Shopware\Core\Checkout\DocumentV2\DocumentEntity;
use Shopware\Core\Checkout\DocumentV2\Service\ReferenceInvoiceLoader;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\TestOrder\TestOrderDocumentNumberGenerator;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageEntity;
use Shopware\Core\System\Locale\LocaleEntity;
use Shopware\Core\System\NumberRange\ValueGenerator\NumberRangeValueGeneratorInterface;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Clock\NativeClock;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(CreditNoteRenderer::class)]
class CreditNoteRendererTest extends TestCase
{
    private const ORDER_ID = '01995837666372fc8eb01ca3aa815ee1';

    /**
     * @var list<string>|null
     */
    private ?array $orderSearchLanguageIdChain = null;

    /**
     * @param array<int, string> $creditItemIds
     * @param array<int, string> $invoicedCreditIds
     * @param array<int, string> $creditNoteCreditIds
     */
    #[DataProvider('creditNoteDataProvider')]
    public function testRender(
        array $creditItemIds,
        array $invoicedCreditIds,
        array $creditNoteCreditIds,
        int $expectedCreditItemsCount,
    ): void {
        $context = Context::createDefaultContext();
        $order = $this->createOrder();
        $orderId = $order->getId();

        $order = $this->addCreditItemsToOrder($order, $creditItemIds);

        $invoiceId = Uuid::randomHex();
        $orderVersionId = Uuid::randomHex();

        $invoiceData = [[
            'id' => $invoiceId,
            'orderId' => $orderId,
            'orderVersionId' => $orderVersionId,
            'versionId' => $orderVersionId,
            'deepLinkCode' => 'deep-link-code',
            'config' => '{"documentNumber": "INVOICE-1"}',
            'documentNumber' => 'INVOICE-1',
        ]];

        $orderSearchResult = new EntitySearchResult(
            OrderDefinition::ENTITY_NAME,
            1,
            new OrderCollection([$order]),
            null,
            new Criteria(),
            $context
        );

        $renderer = $this->createCreditNoteRenderer(
            $orderSearchResult,
            $invoiceData,
            $invoicedCreditIds,
            $creditNoteCreditIds
        );

        $operation = new DocumentGenerateOperation(
            $orderId,
            HtmlRenderer::FILE_EXTENSION,
            [],
            $invoiceId
        );

        $result = $renderer->render(
            [$orderId => $operation],
            $context,
            new DocumentRendererConfig()
        );

        $success = $result->getSuccess();
        static::assertArrayHasKey($orderId, $success);
        static::assertCount(0, $result->getErrors());
        static::assertArrayHasKey($orderId, $success);

        $creditedItems = $success[$orderId]->getParameters()['creditItems'];
        static::assertInstanceOf(OrderLineItemCollection::class, $creditedItems);
        static::assertCount($expectedCreditItemsCount, $creditedItems);

        foreach ($creditedItems as $item) {
            static::assertContains($item->getId(), $creditItemIds);
        }
    }

    #[DataProvider('creditNoteDataProvider')]
    public static function creditNoteDataProvider(): \Generator
    {
        $creditItemId1 = '01995c65601a705fbf9309e7554fdc95';
        $creditItemId2 = '01995c65601a705fbf9309e754dc73b0';
        $creditItemId3 = '01995c81659970f999aa3c8d21a3de3b';

        yield 'filters out no credit items' => [
            'creditItemIds' => [
                $creditItemId1,
            ],
            'invoicedCreditIds' => [],
            'creditNoteCreditIds' => [],
            'expectedCreditItemsCount' => 1,
        ];

        yield 'filters out invoiced credit items' => [
            'creditItemIds' => [
                $creditItemId1,
                $creditItemId2,
            ],
            'invoicedCreditIds' => [
                $creditItemId1,
            ],
            'creditNoteCreditIds' => [],
            'expectedCreditItemsCount' => 1,
        ];

        yield 'filters out already credited credit items in credit notes' => [
            'creditItemIds' => [
                $creditItemId1,
                $creditItemId2,
            ],
            'invoicedCreditIds' => [],
            'creditNoteCreditIds' => [
                $creditItemId1,
            ],
            'expectedCreditItemsCount' => 1,
        ];

        yield 'filters out already credited credit items in credit notes and already invoiced credit items' => [
            'creditItemIds' => [
                $creditItemId1,
                $creditItemId2,
                $creditItemId3,
            ],
            'invoicedCreditIds' => [
                $creditItemId3,
            ],
            'creditNoteCreditIds' => [
                $creditItemId1,
            ],
            'expectedCreditItemsCount' => 1,
        ];
    }

    public function testRenderLoadsTheOrderInItsOwnLanguage(): void
    {
        $context = Context::createDefaultContext();
        $context->assign(['languageIdChain' => [Uuid::randomHex(), Defaults::LANGUAGE_SYSTEM]]);

        $orderVersionId = Uuid::randomHex();
        $invoiceId = Uuid::randomHex();
        $renderer = $this->createCreditNoteRenderer(
            new EntitySearchResult(OrderDefinition::ENTITY_NAME, 1, new OrderCollection([$this->createOrder()]), null, new Criteria(), $context),
            [[
                'id' => $invoiceId,
                'orderId' => self::ORDER_ID,
                'orderVersionId' => $orderVersionId,
                'versionId' => $orderVersionId,
                'deepLinkCode' => 'deep-link-code',
                'config' => '{"documentNumber": "INVOICE-1"}',
                'documentNumber' => 'INVOICE-1',
            ]],
            [],
            []
        );

        $renderer->render(
            [self::ORDER_ID => new DocumentGenerateOperation(self::ORDER_ID, HtmlRenderer::FILE_EXTENSION, [], $invoiceId)],
            $context,
            new DocumentRendererConfig()
        );

        static::assertSame(['language-test-id', Defaults::LANGUAGE_SYSTEM], $this->orderSearchLanguageIdChain);
    }

    public function testRenderReportsTheOrderAsNotFoundWhenTheOrderHasNoLanguage(): void
    {
        $context = Context::createDefaultContext();
        $invoiceId = Uuid::randomHex();
        $renderer = $this->createCreditNoteRenderer(
            new EntitySearchResult(OrderDefinition::ENTITY_NAME, 1, new OrderCollection([$this->createOrder()]), null, new Criteria(), $context),
            [[
                'id' => $invoiceId,
                'orderId' => self::ORDER_ID,
                'orderVersionId' => Defaults::LIVE_VERSION,
                'versionId' => Defaults::LIVE_VERSION,
                'deepLinkCode' => 'deep-link-code',
                'config' => '{"documentNumber": "INVOICE-1"}',
                'documentNumber' => 'INVOICE-1',
            ]],
            [],
            [],
            orderLanguages: [],
        );

        $result = $renderer->render(
            [self::ORDER_ID => new DocumentGenerateOperation(self::ORDER_ID, HtmlRenderer::FILE_EXTENSION, [], $invoiceId)],
            $context,
            new DocumentRendererConfig()
        );

        $error = $result->getOrderError(self::ORDER_ID);
        static::assertInstanceOf(DocumentException::class, $error);
        static::assertSame(DocumentException::orderNotFound(self::ORDER_ID)->getMessage(), $error->getMessage());
    }

    /**
     * @param array<string, string|array<string, string>> $operationConfig
     */
    #[DataProvider('documentNumberDataProvider')]
    #[TestDox('The credit note $_dataName')]
    public function testRenderResolvesTheDocumentNumbers(array $operationConfig, string $expectedNumber): void
    {
        $context = Context::createDefaultContext();
        $order = $this->addCreditItemsToOrder($this->createOrder(), ['01995c65601a705fbf9309e7554fdc95']);
        $orderId = $order->getId();
        $invoiceId = Uuid::randomHex();

        $renderer = $this->createCreditNoteRenderer(
            new EntitySearchResult(OrderDefinition::ENTITY_NAME, 1, new OrderCollection([$order]), null, new Criteria(), $context),
            [[
                'id' => $invoiceId,
                'orderId' => $orderId,
                'orderVersionId' => Uuid::randomHex(),
                'versionId' => Uuid::randomHex(),
                'deepLinkCode' => 'deep-link-code',
                'config' => '{"documentNumber": "INVOICE-1"}',
                'documentNumber' => 'INVOICE-1',
            ]],
            [],
            [],
            generatedNumber: '1000',
        );

        $operation = new DocumentGenerateOperation(
            $orderId,
            HtmlRenderer::FILE_EXTENSION,
            [...$operationConfig, 'filenamePrefix' => 'credit_note_'],
            $invoiceId
        );

        $result = $renderer->render([$orderId => $operation], $context, new DocumentRendererConfig());

        static::assertCount(0, $result->getErrors());
        static::assertArrayHasKey($orderId, $result->getSuccess());
        $rendered = $result->getSuccess()[$orderId];

        static::assertSame($expectedNumber, $rendered->getNumber());
        static::assertSame('credit_note_' . $expectedNumber, $rendered->getName());
        static::assertSame($expectedNumber, $rendered->getConfig()['documentNumber']);
        static::assertEquals(
            ['creditNoteNumber' => $expectedNumber, 'invoiceNumber' => 'INVOICE-1'],
            $rendered->getConfig()['custom'],
        );
    }

    public static function documentNumberDataProvider(): \Generator
    {
        yield 'uses the document number of the operation' => [
            'operationConfig' => ['documentNumber' => 'CREDIT_NOTE_9999'],
            'expectedNumber' => 'CREDIT_NOTE_9999',
        ];

        yield 'takes its number from the number range without a document number' => [
            'operationConfig' => [],
            'expectedNumber' => '1000',
        ];

        yield 'refers to the number of the referenced invoice, not to a custom invoice number' => [
            'operationConfig' => ['custom' => ['invoiceNumber' => 'INVOICE_9999']],
            'expectedNumber' => '1000',
        ];
    }

    public function testTestOrderClaimsNoNumberRangeValue(): void
    {
        $context = Context::createDefaultContext();
        $order = $this->addCreditItemsToOrder($this->createOrder(), ['01995c65601a705fbf9309e7554fdc95']);
        $order->setOrderNumber('10001');
        $order->setIsTest(true);

        $invoice = new DocumentEntity();
        $invoice->setId(Uuid::randomHex());
        $invoice->setDocumentNumber('TEST-10001');

        $numberRangeValueGenerator = $this->createMock(NumberRangeValueGeneratorInterface::class);
        $numberRangeValueGenerator->expects($this->never())->method('getValue');

        $renderer = $this->createCreditNoteRenderer(
            new EntitySearchResult(OrderDefinition::ENTITY_NAME, 1, new OrderCollection([$order]), null, new Criteria(), $context),
            [[
                'id' => $invoice->getId(),
                'orderId' => $order->getId(),
                'orderVersionId' => Defaults::LIVE_VERSION,
                'versionId' => Defaults::LIVE_VERSION,
                'deepLinkCode' => 'deep-link-code',
                'config' => '{"documentNumber": "TEST-10001"}',
                'documentNumber' => 'TEST-10001',
            ]],
            invoiceCreditIds: [],
            creditNoteCreditIds: [],
            numberRangeValueGenerator: $numberRangeValueGenerator,
            testOrderDocumentNumberGenerator: new TestOrderDocumentNumberGenerator(new StaticEntityRepository([new DocumentCollection([$invoice])])),
        );

        $result = $renderer->render(
            [$order->getId() => new DocumentGenerateOperation($order->getId(), HtmlRenderer::FILE_EXTENSION, [], $invoice->getId())],
            $context,
            new DocumentRendererConfig()
        );

        static::assertSame([], $result->getErrors());
        // the invoice of the test order took the order number already
        static::assertSame('TEST-10001-2', $result->getOrderSuccess($order->getId())?->getNumber());
    }

    public function testRenderThrowErrorWhenNoInvoiceExists(): void
    {
        $context = Context::createDefaultContext();
        $order = $this->createOrder();
        $orderId = $order->getId();

        $order = $this->addCreditItemsToOrder($order, ['01995c65601a705fbf9309e7554fdc95']);

        $invoiceData = [];

        $orderSearchResult = new EntitySearchResult(
            OrderDefinition::ENTITY_NAME,
            1,
            new OrderCollection([$order]),
            null,
            new Criteria(),
            $context
        );

        $renderer = $this->createCreditNoteRenderer(
            $orderSearchResult,
            $invoiceData,
            [],
            []
        );

        $operation = new DocumentGenerateOperation(
            $orderId,
        );

        $result = $renderer->render(
            [$orderId => $operation],
            $context,
            new DocumentRendererConfig()
        );

        static::assertCount(0, $result->getSuccess());
        static::assertArrayHasKey($orderId, $result->getErrors());

        $error = $result->getErrors()[$orderId];
        static::assertInstanceOf(DocumentException::class, $error);
        static::assertSame(
            'Unable to generate document. Can not generate credit note document because no invoice document exists. OrderId: ' . self::ORDER_ID,
            $error->getMessage()
        );
    }

    public function testRenderThrowErrorWhenNoCreditItemsExists(): void
    {
        $context = Context::createDefaultContext();
        $order = $this->createOrder();
        $orderId = $order->getId();

        $invoiceId = Uuid::randomHex();
        $orderVersionId = Uuid::randomHex();

        $invoiceData = [[
            'id' => $invoiceId,
            'orderId' => $orderId,
            'orderVersionId' => $orderVersionId,
            'versionId' => $orderVersionId,
            'deepLinkCode' => 'deep-link-code',
            'config' => '{"documentNumber": "INVOICE-1"}',
            'documentNumber' => 'INVOICE-1',
        ]];

        $orderSearchResult = new EntitySearchResult(
            OrderDefinition::ENTITY_NAME,
            1,
            new OrderCollection([$order]),
            null,
            new Criteria(),
            $context
        );

        $renderer = $this->createCreditNoteRenderer(
            $orderSearchResult,
            $invoiceData,
            [],
            []
        );

        $operation = new DocumentGenerateOperation(
            $orderId,
            HtmlRenderer::FILE_EXTENSION,
            [],
            $invoiceId
        );

        $result = $renderer->render(
            [$orderId => $operation],
            $context,
            new DocumentRendererConfig()
        );

        static::assertCount(0, $result->getSuccess());
        static::assertArrayHasKey($orderId, $result->getErrors());

        $error = $result->getErrors()[$orderId];
        static::assertInstanceOf(DocumentException::class, $error);
        static::assertSame(
            'Unable to generate document. Can not generate credit note document because no credit line items exists. OrderId: ' . self::ORDER_ID,
            $error->getMessage()
        );
    }

    public function testRenderThrowErrorWhenAllCreditItemsAreAlreadyProcessed(): void
    {
        $context = Context::createDefaultContext();
        $order = $this->createOrder();
        $orderId = $order->getId();

        $order = $this->addCreditItemsToOrder(
            $order,
            [
                '01995c65601a705fbf9309e7554fdc95',
                '01995c65601a705fbf9309e754dc73b0',
            ]
        );

        $invoiceId = Uuid::randomHex();
        $orderVersionId = Uuid::randomHex();

        $invoiceData = [[
            'id' => $invoiceId,
            'orderId' => $orderId,
            'orderVersionId' => $orderVersionId,
            'versionId' => $orderVersionId,
            'deepLinkCode' => 'deep-link-code',
            'config' => '{"documentNumber": "INVOICE-1"}',
            'documentNumber' => 'INVOICE-1',
        ]];

        $orderSearchResult = new EntitySearchResult(
            OrderDefinition::ENTITY_NAME,
            1,
            new OrderCollection([$order]),
            null,
            new Criteria(),
            $context
        );

        $renderer = $this->createCreditNoteRenderer(
            $orderSearchResult,
            $invoiceData,
            ['01995c65601a705fbf9309e7554fdc95'],
            ['01995c65601a705fbf9309e754dc73b0']
        );

        $operation = new DocumentGenerateOperation(
            $orderId,
            HtmlRenderer::FILE_EXTENSION,
            [],
            $invoiceId
        );

        $result = $renderer->render(
            [$orderId => $operation],
            $context,
            new DocumentRendererConfig()
        );

        $errors = $result->getErrors();

        static::assertCount(0, $result->getSuccess());
        static::assertArrayHasKey($orderId, $errors);

        static::assertInstanceOf(DocumentException::class, $errors[$orderId]);
        static::assertSame(
            'Unable to generate document. Can not generate credit note document because no unprocessed credit line items exists. OrderId: ' . self::ORDER_ID,
            $errors[$orderId]->getMessage()
        );
    }

    private function createOrder(): OrderEntity
    {
        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);
        $order->setSalesChannelId(Uuid::randomHex());
        $order->setVersionId(Defaults::LIVE_VERSION);

        $language = new LanguageEntity();
        $language->setId('language-test-id');
        $localeEntity = new LocaleEntity();
        $localeEntity->setCode('en-GB');
        $language->setLocale($localeEntity);

        $order->setLanguage($language);
        $order->setLanguageId('language-test-id');

        $order->setPrice(new CartPrice(
            100,
            100,
            100,
            new CalculatedTaxCollection(),
            new TaxRuleCollection(),
            CartPrice::TAX_STATE_GROSS
        ));
        $order->setPositionPrice(100);
        $order->setTaxStatus(CartPrice::TAX_STATE_GROSS);

        return $order;
    }

    /**
     * @param array<int, string> $creditItemIds
     */
    private function addCreditItemsToOrder(OrderEntity $order, array $creditItemIds): OrderEntity
    {
        $creditItemsCollection = new OrderLineItemCollection();

        foreach ($creditItemIds as $index => $creditItemId) {
            $creditItemsCollection->add((new OrderLineItemEntity())->assign([
                'id' => $creditItemId,
                'type' => 'credit',
                'label' => 'credit-item-' . ($index + 1),
                'quantity' => 1,
                'unitPrice' => 100.0,
                'totalPrice' => 100.0,
            ]));
        }

        $order->setLineItems($creditItemsCollection);

        return $order;
    }

    /**
     * @param EntitySearchResult<OrderCollection> $orderSearchResult
     * @param array{}|array<int, array<string, string>> $invoiceData
     * @param array<int, string> $invoiceCreditIds
     * @param array<int, string> $creditNoteCreditIds
     * @param list<array<string, string>> $orderLanguages rows of the order language query
     */
    private function createCreditNoteRenderer(
        EntitySearchResult $orderSearchResult,
        array $invoiceData,
        array $invoiceCreditIds,
        array $creditNoteCreditIds,
        string $generatedNumber = '',
        array $orderLanguages = [['language_id' => 'language-test-id', 'ids' => self::ORDER_ID]],
        ?NumberRangeValueGeneratorInterface $numberRangeValueGenerator = null,
        ?TestOrderDocumentNumberGenerator $testOrderDocumentNumberGenerator = null,
    ): CreditNoteRenderer {
        $orderRepository = static::createStub(EntityRepository::class);
        $orderRepository->method('search')->willReturnCallback(function (Criteria $criteria, Context $context) use ($orderSearchResult): EntitySearchResult {
            $this->orderSearchLanguageIdChain = $context->getLanguageIdChain();

            return $orderSearchResult;
        });
        $orderRepository->method('createVersion')->willReturn('new-order-version-id');

        $queryBuilder = static::createStub(QueryBuilder::class);
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('innerJoin')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('andWhere')->willReturnSelf();
        $queryBuilder->method('setParameter')->willReturnSelf();
        $queryBuilder->method('orderBy')->willReturnSelf();
        $queryBuilder->method('addOrderBy')->willReturnSelf();

        $result = static::createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn($invoiceData);
        $queryBuilder->method('executeQuery')->willReturn($result);

        $connection = static::createStub(Connection::class);

        $connection->method('createQueryBuilder')->willReturn($queryBuilder);
        $referenceInvoiceLoader = new ReferenceInvoiceLoader($connection);

        $connection->method('fetchAllAssociative')->willReturn($orderLanguages);

        /*
        fetchFirstColumn has to return different results based on the parameter shape:
            getCreditIdsOnInvoiceDocument > credit items already part of the invoice
            getPreviouslyCreditedIdsForInvoice > credit items already part of other credit notes
        */
        $connection->method('fetchFirstColumn')
            ->willReturnCallback(static function ($sql, $params) use ($invoiceCreditIds, $creditNoteCreditIds): array {
                if (\array_key_exists('creditTechnicalName', $params)) {
                    return array_map(static fn (string $hexIds): string => Uuid::fromHexToBytes($hexIds), $creditNoteCreditIds);
                }

                return array_map(static fn (string $hexIds): string => Uuid::fromHexToBytes($hexIds), $invoiceCreditIds);
            });

        if ($numberRangeValueGenerator === null) {
            $numberRangeValueGenerator = static::createStub(NumberRangeValueGeneratorInterface::class);
            $numberRangeValueGenerator->method('getValue')->willReturn($generatedNumber);
        }

        return new CreditNoteRenderer(
            $orderRepository,
            new DocumentConfigLoader(
                static::createStub(
                    EntityRepository::class
                ),
                static::createStub(EntityRepository::class)
            ),
            static::createStub(EventDispatcherInterface::class),
            $numberRangeValueGenerator,
            $referenceInvoiceLoader,
            $connection,
            static::createStub(DocumentFileRendererRegistry::class),
            new NativeClock(),
            static::createStub(IntraCommunityTaxResolver::class),
            $testOrderDocumentNumberGenerator ?? static::createStub(TestOrderDocumentNumberGenerator::class),
        );
    }
}
