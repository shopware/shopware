<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Document\Renderer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Document\Renderer\DocumentRendererConfig;
use Shopware\Core\Checkout\Document\Renderer\RendererResult;
use Shopware\Core\Checkout\Document\Renderer\StornoRenderer;
use Shopware\Core\Checkout\Document\Service\DocumentConfigLoader;
use Shopware\Core\Checkout\Document\Service\DocumentFileRendererRegistry;
use Shopware\Core\Checkout\Document\Service\HtmlRenderer;
use Shopware\Core\Checkout\Document\Struct\DocumentGenerateOperation;
use Shopware\Core\Checkout\DocumentV2\DocumentCollection;
use Shopware\Core\Checkout\DocumentV2\DocumentEntity;
use Shopware\Core\Checkout\DocumentV2\Service\ReferenceInvoiceLoader;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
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
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(StornoRenderer::class)]
class StornoRendererTest extends TestCase
{
    private const ORDER_ID = '019a9b1ed0a47e1fa4b1a3a5ba6c2f10';

    public function testTestOrderClaimsNoNumberRangeValue(): void
    {
        $order = $this->createOrder(isTest: true);

        $numberRangeValueGenerator = $this->createMock(NumberRangeValueGeneratorInterface::class);
        $numberRangeValueGenerator->expects($this->never())->method('getValue');

        $result = $this->render($order, $numberRangeValueGenerator, invoiceNumber: 'TEST-10001');

        static::assertSame([], $result->getErrors());
        // the invoice of the test order took the order number already
        static::assertSame('TEST-10001-2', $result->getOrderSuccess(self::ORDER_ID)?->getNumber());
    }

    public function testLiveOrderTakesTheNextNumberRangeValue(): void
    {
        $order = $this->createOrder(isTest: false);

        $numberRangeValueGenerator = $this->createMock(NumberRangeValueGeneratorInterface::class);
        $numberRangeValueGenerator->expects($this->once())->method('getValue')->willReturn('1000');

        $result = $this->render($order, $numberRangeValueGenerator, invoiceNumber: '1000');

        static::assertSame([], $result->getErrors());
        static::assertSame('1000', $result->getOrderSuccess(self::ORDER_ID)?->getNumber());
    }

    private function render(OrderEntity $order, NumberRangeValueGeneratorInterface $numberRangeValueGenerator, string $invoiceNumber): RendererResult
    {
        $context = Context::createDefaultContext();

        $invoice = new DocumentEntity();
        $invoice->setId(Uuid::randomHex());
        $invoice->setDocumentNumber($invoiceNumber);

        $orderRepository = static::createStub(EntityRepository::class);
        $orderRepository->method('search')->willReturn(
            new EntitySearchResult(OrderDefinition::ENTITY_NAME, 1, new OrderCollection([$order]), null, new Criteria(), $context)
        );

        $connection = $this->createConnection([
            'id' => $invoice->getId(),
            'orderId' => $order->getId(),
            'orderVersionId' => Defaults::LIVE_VERSION,
            'versionId' => Defaults::LIVE_VERSION,
            'deepLinkCode' => 'deep-link-code',
            'config' => \sprintf('{"documentNumber": "%s"}', $invoiceNumber),
            'documentNumber' => $invoiceNumber,
        ]);

        $renderer = new StornoRenderer(
            $orderRepository,
            new DocumentConfigLoader(static::createStub(EntityRepository::class), static::createStub(EntityRepository::class)),
            static::createStub(EventDispatcherInterface::class),
            $numberRangeValueGenerator,
            new ReferenceInvoiceLoader($connection),
            $connection,
            static::createStub(DocumentFileRendererRegistry::class),
            static::createStub(ValidatorInterface::class),
            new NativeClock(),
            new TestOrderDocumentNumberGenerator(new StaticEntityRepository([new DocumentCollection([$invoice])])),
        );

        return $renderer->render(
            [$order->getId() => new DocumentGenerateOperation($order->getId(), HtmlRenderer::FILE_EXTENSION, [], $invoice->getId())],
            $context,
            new DocumentRendererConfig()
        );
    }

    /**
     * @param array<string, string> $invoiceData
     */
    private function createConnection(array $invoiceData): Connection
    {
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
        $result->method('fetchAllAssociative')->willReturn([$invoiceData]);
        $queryBuilder->method('executeQuery')->willReturn($result);

        $connection = static::createStub(Connection::class);
        $connection->method('createQueryBuilder')->willReturn($queryBuilder);
        $connection->method('fetchAllAssociative')->willReturn([
            [
                'language_id' => 'language-test-id',
                'ids' => self::ORDER_ID,
            ],
        ]);

        return $connection;
    }

    private function createOrder(bool $isTest): OrderEntity
    {
        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);
        $order->setOrderNumber('10001');
        $order->setSalesChannelId(Uuid::randomHex());
        $order->setVersionId(Defaults::LIVE_VERSION);
        $order->setIsTest($isTest);
        $order->setLineItems(new OrderLineItemCollection());

        $locale = new LocaleEntity();
        $locale->setCode('en-GB');
        $language = new LanguageEntity();
        $language->setId('language-test-id');
        $language->setLocale($locale);
        $order->setLanguage($language);
        $order->setLanguageId('language-test-id');

        $order->setPrice(new CartPrice(100, 100, 100, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));
        $order->setPositionPrice(100);
        $order->setShippingTotal(0);
        $order->setAmountNet(100);
        $order->setAmountTotal(100);
        $order->setTaxStatus(CartPrice::TAX_STATE_GROSS);

        return $order;
    }
}
