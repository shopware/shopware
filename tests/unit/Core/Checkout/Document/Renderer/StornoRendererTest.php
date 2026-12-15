<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Document\Renderer;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Tax\IntraCommunityTaxResolver;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Document\DocumentException;
use Shopware\Core\Checkout\Document\Renderer\DocumentRendererConfig;
use Shopware\Core\Checkout\Document\Renderer\StornoRenderer;
use Shopware\Core\Checkout\Document\Service\DocumentConfigLoader;
use Shopware\Core\Checkout\Document\Service\DocumentFileRendererRegistry;
use Shopware\Core\Checkout\Document\Struct\DocumentGenerateOperation;
use Shopware\Core\Checkout\DocumentV2\DocumentCollection;
use Shopware\Core\Checkout\DocumentV2\DocumentEntity;
use Shopware\Core\Checkout\DocumentV2\Service\ReferenceInvoiceLoader;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\TestOrder\TestOrderDocumentNumberGenerator;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageEntity;
use Shopware\Core\System\Locale\LocaleEntity;
use Shopware\Core\System\NumberRange\ValueGenerator\NumberRangeValueGeneratorInterface;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\Doctrine\FakeQueryBuilder;
use Symfony\Component\Clock\NativeClock;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(StornoRenderer::class)]
class StornoRendererTest extends TestCase
{
    private const ORDER_ID = '0192b305fddb7347be83a311a82f0649';

    /**
     * @var list<string>|null
     */
    private ?array $orderSearchLanguageIdChain = null;

    public function testRenderLoadsTheOrderInItsOwnLanguage(): void
    {
        $context = Context::createDefaultContext();
        $context->assign(['languageIdChain' => [Uuid::randomHex(), Defaults::LANGUAGE_SYSTEM]]);

        $renderer = $this->createRenderer([
            ['language_id' => Defaults::LANGUAGE_SYSTEM, 'parent_id' => null, 'ids' => self::ORDER_ID],
        ]);

        $renderer->render([self::ORDER_ID => new DocumentGenerateOperation(self::ORDER_ID)], $context, new DocumentRendererConfig());

        static::assertSame([Defaults::LANGUAGE_SYSTEM], $this->orderSearchLanguageIdChain);
    }

    public function testRenderReportsTheOrderAsNotFoundWhenTheInvoicedOrderVersionHasNoLanguage(): void
    {
        $renderer = $this->createRenderer(orderLanguages: []);

        $result = $renderer->render(
            [self::ORDER_ID => new DocumentGenerateOperation(self::ORDER_ID)],
            Context::createDefaultContext(),
            new DocumentRendererConfig()
        );

        $error = $result->getOrderError(self::ORDER_ID);
        static::assertInstanceOf(DocumentException::class, $error);
        static::assertSame(DocumentException::orderNotFound(self::ORDER_ID)->getMessage(), $error->getMessage());
    }

    public function testTestOrderClaimsNoNumberRangeValue(): void
    {
        $invoice = new DocumentEntity();
        $invoice->setId(Uuid::randomHex());
        $invoice->setDocumentNumber('TEST-10001');

        $numberRangeValueGenerator = $this->createMock(NumberRangeValueGeneratorInterface::class);
        $numberRangeValueGenerator->expects($this->never())->method('getValue');

        $renderer = $this->createRenderer(
            order: $this->createOrder(isTest: true),
            numberRangeValueGenerator: $numberRangeValueGenerator,
            testOrderDocumentNumberGenerator: new TestOrderDocumentNumberGenerator(new StaticEntityRepository([new DocumentCollection([$invoice])])),
        );

        $result = $renderer->render(
            [self::ORDER_ID => new DocumentGenerateOperation(self::ORDER_ID)],
            Context::createDefaultContext(),
            new DocumentRendererConfig()
        );

        static::assertSame([], $result->getErrors());
        // the invoice of the test order took the order number already
        static::assertSame('TEST-10001-2', $result->getOrderSuccess(self::ORDER_ID)?->getNumber());
    }

    public function testLiveOrderTakesTheNextNumberRangeValue(): void
    {
        $numberRangeValueGenerator = $this->createMock(NumberRangeValueGeneratorInterface::class);
        $numberRangeValueGenerator->expects($this->once())->method('getValue')->willReturn('1000');

        $renderer = $this->createRenderer(
            order: $this->createOrder(isTest: false),
            numberRangeValueGenerator: $numberRangeValueGenerator,
        );

        $result = $renderer->render(
            [self::ORDER_ID => new DocumentGenerateOperation(self::ORDER_ID)],
            Context::createDefaultContext(),
            new DocumentRendererConfig()
        );

        static::assertSame([], $result->getErrors());
        static::assertSame('1000', $result->getOrderSuccess(self::ORDER_ID)?->getNumber());
    }

    /**
     * @param list<array<string, string|null>> $orderLanguages rows of the order language query
     */
    private function createRenderer(
        array $orderLanguages = [['language_id' => Defaults::LANGUAGE_SYSTEM, 'parent_id' => null, 'ids' => self::ORDER_ID]],
        ?OrderEntity $order = null,
        ?NumberRangeValueGeneratorInterface $numberRangeValueGenerator = null,
        ?TestOrderDocumentNumberGenerator $testOrderDocumentNumberGenerator = null,
    ): StornoRenderer {
        if ($order === null) {
            $order = new OrderEntity();
            $order->setId(self::ORDER_ID);
        }

        $orderRepository = StaticEntityRepository::of(OrderCollection::class, [
            function (Criteria $criteria, Context $context) use ($order): OrderCollection {
                $this->orderSearchLanguageIdChain = $context->getLanguageIdChain();

                return new OrderCollection([$order]);
            },
        ]);

        $referenceInvoiceLoaderConnection = static::createStub(Connection::class);
        $referenceInvoiceLoaderConnection->method('createQueryBuilder')->willReturn(new FakeQueryBuilder(
            $referenceInvoiceLoaderConnection,
            [[
                'id' => Uuid::randomHex(),
                'orderId' => self::ORDER_ID,
                'orderVersionId' => Defaults::LIVE_VERSION,
                'versionId' => Defaults::LIVE_VERSION,
                'deepLinkCode' => '',
                'config' => '{"documentNumber":"1000"}',
                'documentNumber' => '1000',
            ]],
        ));

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn($orderLanguages);

        return new StornoRenderer(
            $orderRepository,
            new DocumentConfigLoader(static::createStub(EntityRepository::class), static::createStub(EntityRepository::class)),
            static::createStub(EventDispatcherInterface::class),
            $numberRangeValueGenerator ?? static::createStub(NumberRangeValueGeneratorInterface::class),
            new ReferenceInvoiceLoader($referenceInvoiceLoaderConnection),
            $connection,
            static::createStub(DocumentFileRendererRegistry::class),
            new NativeClock(),
            static::createStub(IntraCommunityTaxResolver::class),
            $testOrderDocumentNumberGenerator ?? static::createStub(TestOrderDocumentNumberGenerator::class),
        );
    }

    private function createOrder(bool $isTest): OrderEntity
    {
        $locale = new LocaleEntity();
        $locale->setCode('en-GB');

        $language = new LanguageEntity();
        $language->setId(Defaults::LANGUAGE_SYSTEM);
        $language->setLocale($locale);

        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);
        $order->setOrderNumber('10001');
        $order->setIsTest($isTest);
        $order->setSalesChannelId(Uuid::randomHex());
        $order->setLanguageId($language->getId());
        $order->setLanguage($language);
        $order->setPrice(new CartPrice(100, 100, 100, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS));
        $order->setShippingTotal(0);
        $order->setAmountNet(100);
        $order->setAmountTotal(100);

        return $order;
    }
}
