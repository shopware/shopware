<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Document\Renderer;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Document\DocumentException;
use Shopware\Core\Checkout\Document\Renderer\DeliveryNoteRenderer;
use Shopware\Core\Checkout\Document\Renderer\DocumentRendererConfig;
use Shopware\Core\Checkout\Document\Service\DocumentConfigLoader;
use Shopware\Core\Checkout\Document\Service\DocumentFileRendererRegistry;
use Shopware\Core\Checkout\Document\Struct\DocumentGenerateOperation;
use Shopware\Core\Checkout\DocumentV2\DocumentCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryEntity;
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
#[CoversClass(DeliveryNoteRenderer::class)]
class DeliveryNoteRendererTest extends TestCase
{
    public function testRenderCreatesNewOrderVersion(): void
    {
        $context = Context::createDefaultContext();

        $documentConfigLoaderMock = new DocumentConfigLoader(
            static::createStub(EntityRepository::class),
            static::createStub(EntityRepository::class)
        );

        $order = $this->createOrder();
        $orderId = $order->getId();
        $orderSearchResult = new EntitySearchResult(
            OrderDefinition::ENTITY_NAME,
            1,
            new OrderCollection([$order]),
            null,
            new Criteria(),
            $context
        );

        $orderRepositoryMock = $this->createMock(EntityRepository::class);
        $orderRepositoryMock
            ->expects($this->once())
            ->method('search')
            ->willReturn($orderSearchResult);

        $orderRepositoryMock
            ->expects($this->once())
            ->method('createVersion')
            ->willReturn('new-order-version-id');

        $connectionMock = $this->createMock(Connection::class);
        $connectionMock
            ->expects($this->once())
            ->method('fetchAllAssociative')
            ->willReturn([
                [
                    'language_id' => Defaults::LANGUAGE_SYSTEM,
                    'ids' => $orderId,
                ],
            ]);

        $deliveryNoteRenderer = new DeliveryNoteRenderer(
            $orderRepositoryMock,
            $documentConfigLoaderMock,
            static::createStub(EventDispatcherInterface::class),
            static::createStub(NumberRangeValueGeneratorInterface::class),
            $connectionMock,
            static::createStub(DocumentFileRendererRegistry::class),
            new NativeClock(),
            static::createStub(TestOrderDocumentNumberGenerator::class),
        );

        $operations = [
            $orderId => new DocumentGenerateOperation(
                $orderId
            ),
        ];

        $result = $deliveryNoteRenderer->render($operations, $context, new DocumentRendererConfig());

        static::assertArrayHasKey($orderId, $result->getSuccess());
        static::assertCount(0, $result->getErrors());
    }

    public function testRenderLoadsTheOrderInItsOwnLanguage(): void
    {
        $context = Context::createDefaultContext();
        $context->assign(['languageIdChain' => [Uuid::randomHex(), Defaults::LANGUAGE_SYSTEM]]);

        $order = $this->createOrder();
        $orderId = $order->getId();
        $orderLanguageId = Uuid::randomHex();

        $languageIdChain = null;
        $orderRepository = StaticEntityRepository::of(OrderCollection::class, [
            static function (Criteria $criteria, Context $context) use (&$languageIdChain, $order): OrderCollection {
                $languageIdChain = $context->getLanguageIdChain();

                return new OrderCollection([$order]);
            },
        ]);

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([
            ['language_id' => $orderLanguageId, 'parent_id' => null, 'ids' => $orderId],
        ]);

        $renderer = new DeliveryNoteRenderer(
            $orderRepository,
            new DocumentConfigLoader(static::createStub(EntityRepository::class), static::createStub(EntityRepository::class)),
            static::createStub(EventDispatcherInterface::class),
            static::createStub(NumberRangeValueGeneratorInterface::class),
            $connection,
            static::createStub(DocumentFileRendererRegistry::class),
            new NativeClock(),
            static::createStub(TestOrderDocumentNumberGenerator::class),
        );

        $renderer->render([$orderId => new DocumentGenerateOperation($orderId)], $context, new DocumentRendererConfig());

        static::assertSame([$orderLanguageId, Defaults::LANGUAGE_SYSTEM], $languageIdChain);
    }

    public function testRenderFailsBeforeReservingANumberForADeliveryOfAnotherOrder(): void
    {
        $order = $this->createOrder();
        $orderDelivery = new OrderDeliveryEntity();
        $orderDelivery->setId(Uuid::randomHex());
        $order->setDeliveries(new OrderDeliveryCollection([$orderDelivery]));

        $numberRangeValueGenerator = $this->createMock(NumberRangeValueGeneratorInterface::class);
        $numberRangeValueGenerator->expects($this->never())->method('getValue');

        $foreignDeliveryId = Uuid::randomHex();
        $operation = new DocumentGenerateOperation($order->getId(), config: ['custom' => ['orderDeliveryId' => $foreignDeliveryId]]);

        $result = $this->createRenderer($order, $numberRangeValueGenerator)
            ->render([$order->getId() => $operation], Context::createDefaultContext(), new DocumentRendererConfig());

        static::assertSame([], $result->getSuccess());
        static::assertEquals(
            DocumentException::orderDeliveryNotFound($foreignDeliveryId, $order->getId()),
            $result->getErrors()[$order->getId()] ?? null,
        );
    }

    public function testTestOrderClaimsNoNumberRangeValue(): void
    {
        $order = $this->createOrder();
        $order->setOrderNumber('10001');
        $order->setIsTest(true);

        $numberRangeValueGenerator = $this->createMock(NumberRangeValueGeneratorInterface::class);
        $numberRangeValueGenerator->expects($this->never())->method('getValue');

        $renderer = $this->createRenderer(
            $order,
            $numberRangeValueGenerator,
            new TestOrderDocumentNumberGenerator(new StaticEntityRepository([new DocumentCollection()])),
        );

        $result = $renderer->render(
            [$order->getId() => new DocumentGenerateOperation($order->getId())],
            Context::createDefaultContext(),
            new DocumentRendererConfig()
        );

        static::assertSame([], $result->getErrors());
        static::assertSame('TEST-10001', $result->getOrderSuccess($order->getId())?->getNumber());
    }

    public function testRenderFailsForAnOrderDeliveryIdThatIsNoString(): void
    {
        $order = $this->createOrder();
        $operation = new DocumentGenerateOperation($order->getId(), config: ['custom' => ['orderDeliveryId' => ['not', 'an', 'id']]]);

        $result = $this->createRenderer($order, static::createStub(NumberRangeValueGeneratorInterface::class))
            ->render([$order->getId() => $operation], Context::createDefaultContext(), new DocumentRendererConfig());

        static::assertEquals(
            DocumentException::invalidRequestParameter('custom.orderDeliveryId'),
            $result->getErrors()[$order->getId()] ?? null,
        );
    }

    private function createRenderer(
        OrderEntity $order,
        NumberRangeValueGeneratorInterface $numberRangeValueGenerator,
        ?TestOrderDocumentNumberGenerator $testOrderDocumentNumberGenerator = null,
    ): DeliveryNoteRenderer {
        $context = Context::createDefaultContext();

        $orderRepository = static::createStub(EntityRepository::class);
        $orderRepository->method('search')->willReturn(new EntitySearchResult(
            OrderDefinition::ENTITY_NAME,
            1,
            new OrderCollection([$order]),
            null,
            new Criteria(),
            $context
        ));

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([
            [
                'language_id' => Defaults::LANGUAGE_SYSTEM,
                'ids' => $order->getId(),
            ],
        ]);

        return new DeliveryNoteRenderer(
            $orderRepository,
            new DocumentConfigLoader(static::createStub(EntityRepository::class), static::createStub(EntityRepository::class)),
            static::createStub(EventDispatcherInterface::class),
            $numberRangeValueGenerator,
            $connection,
            static::createStub(DocumentFileRendererRegistry::class),
            new NativeClock(),
            $testOrderDocumentNumberGenerator ?? static::createStub(TestOrderDocumentNumberGenerator::class),
        );
    }

    private function createOrder(): OrderEntity
    {
        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setSalesChannelId(Uuid::randomHex());
        $order->setVersionId(Defaults::LIVE_VERSION);

        $language = new LanguageEntity();
        $language->setId('language-test-id');
        $localeEntity = new LocaleEntity();
        $localeEntity->setCode('en-GB');
        $language->setLocale($localeEntity);

        $order->setLanguage($language);
        $order->setLanguageId('language-test-id');

        return $order;
    }
}
