<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\Subscriber;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexer;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexingMessage;
use Shopware\Core\Content\Product\Events\ProductBackInStockEvent;
use Shopware\Core\Content\Product\Events\ProductIndexerEvent;
use Shopware\Core\Content\Product\Events\ProductNoLongerAvailableEvent;
use Shopware\Core\Content\Product\Events\ProductStockAlteredEvent;
use Shopware\Core\Content\Product\Subscriber\CheapestPriceAvailabilitySubscriber;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\Telemetry\IndexerMetricsInstrumentor;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(CheapestPriceAvailabilitySubscriber::class)]
class CheapestPriceAvailabilitySubscriberTest extends TestCase
{
    private const PRODUCT_INDEXER_OPTIONS = [
        ProductIndexer::INHERITANCE_UPDATER,
        ProductIndexer::STOCK_UPDATER,
        ProductIndexer::VARIANT_LISTING_UPDATER,
        ProductIndexer::CHILD_COUNT_UPDATER,
        ProductIndexer::MANY_TO_MANY_ID_FIELD_UPDATER,
        ProductIndexer::CATEGORY_DENORMALIZER_UPDATER,
        ProductIndexer::CHEAPEST_PRICE_UPDATER,
        ProductIndexer::RATING_AVERAGE_UPDATER,
        ProductIndexer::STREAM_UPDATER,
        ProductIndexer::SEARCH_KEYWORD_UPDATER,
    ];

    public function testSubscribedEvents(): void
    {
        static::assertSame(
            [
                ProductNoLongerAvailableEvent::class => 'onAvailabilityFlipped',
                ProductBackInStockEvent::class => 'onAvailabilityFlipped',
                ProductStockAlteredEvent::class => 'scheduleCheapestPriceUpdate',
                ProductIndexerEvent::class => 'onProductsIndexed',
            ],
            CheapestPriceAvailabilitySubscriber::getSubscribedEvents()
        );
    }

    public function testSchedulesCheapestPriceOnlyIndexingForRuntimeAvailabilityFlip(): void
    {
        $variantId = Uuid::randomHex();
        $parentId = Uuid::randomHex();
        $context = Context::createDefaultContext(new SalesChannelApiSource(Uuid::randomHex()));

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchAllKeyValue')
            ->willReturn([$variantId => $parentId]);

        $dispatched = null;
        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(static function (object $message) use (&$dispatched): Envelope {
                $dispatched = $message;

                return new Envelope($message);
            });

        $subscriber = new CheapestPriceAvailabilitySubscriber(
            $connection,
            $this->createIndexerRegistry(),
            $messageBus,
            static::createStub(LoggerInterface::class)
        );

        $subscriber->onAvailabilityFlipped(new ProductNoLongerAvailableEvent([$variantId], $context));
        $subscriber->scheduleCheapestPriceUpdate(new ProductStockAlteredEvent([$variantId], $context));

        static::assertInstanceOf(ProductIndexingMessage::class, $dispatched);
        static::assertSame([$parentId, $variantId], $dispatched->getData());
        static::assertSame('product.indexer', $dispatched->getIndexer());
        static::assertInstanceOf(SystemSource::class, $dispatched->getContext()->getSource());

        static::assertTrue(
            $dispatched->allow(ProductIndexer::CHEAPEST_PRICE_UPDATER),
            'The cheapest price updater must run for the scheduled message'
        );

        foreach ([...self::PRODUCT_INDEXER_OPTIONS, ProductIndexer::STATES_UPDATER, 'product.seo-url'] as $option) {
            if ($option === ProductIndexer::CHEAPEST_PRICE_UPDATER) {
                continue;
            }

            static::assertFalse(
                $dispatched->allow($option),
                \sprintf('Updater "%s" must be skipped for the scheduled message', $option)
            );
        }
    }

    public function testSchedulesCheapestPriceUpdateWhenProductIsBackInStock(): void
    {
        $variantId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn([$variantId => Uuid::randomHex()]);

        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        $subscriber = new CheapestPriceAvailabilitySubscriber(
            $connection,
            $this->createIndexerRegistry(),
            $messageBus,
            static::createStub(LoggerInterface::class)
        );

        $subscriber->onAvailabilityFlipped(new ProductBackInStockEvent([$variantId], $context));
        $subscriber->scheduleCheapestPriceUpdate(new ProductStockAlteredEvent([$variantId], $context));
    }

    public function testMatchesFlippedProductsRegardlessOfIdCase(): void
    {
        $variantId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn([$variantId => Uuid::randomHex()]);

        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        $subscriber = new CheapestPriceAvailabilitySubscriber(
            $connection,
            $this->createIndexerRegistry(),
            $messageBus,
            static::createStub(LoggerInterface::class)
        );

        $subscriber->onAvailabilityFlipped(new ProductNoLongerAvailableEvent([$variantId], $context));
        $subscriber->scheduleCheapestPriceUpdate(new ProductStockAlteredEvent([strtoupper($variantId)], $context));
    }

    public function testIgnoresIndexerDrivenAvailabilityFlips(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchAllKeyValue');

        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->expects($this->never())->method('dispatch');

        $subscriber = new CheapestPriceAvailabilitySubscriber(
            $connection,
            $this->createIndexerRegistry(),
            $messageBus,
            static::createStub(LoggerInterface::class)
        );

        $subscriber->onAvailabilityFlipped(
            new ProductNoLongerAvailableEvent([Uuid::randomHex()], Context::createDefaultContext())
        );
    }

    public function testIgnoresStockAlterationsWithoutAvailabilityFlip(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchAllKeyValue');

        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->expects($this->never())->method('dispatch');

        $subscriber = new CheapestPriceAvailabilitySubscriber(
            $connection,
            $this->createIndexerRegistry(),
            $messageBus,
            static::createStub(LoggerInterface::class)
        );

        $subscriber->scheduleCheapestPriceUpdate(
            new ProductStockAlteredEvent([Uuid::randomHex()], Context::createDefaultContext())
        );
    }

    public function testOnlySchedulesForProductsContainedInTheStockAlteration(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchAllKeyValue');

        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->expects($this->never())->method('dispatch');

        $subscriber = new CheapestPriceAvailabilitySubscriber(
            $connection,
            $this->createIndexerRegistry(),
            $messageBus,
            static::createStub(LoggerInterface::class)
        );

        $subscriber->onAvailabilityFlipped(
            new ProductNoLongerAvailableEvent([Uuid::randomHex()], Context::createDefaultContext())
        );
        $subscriber->scheduleCheapestPriceUpdate(
            new ProductStockAlteredEvent([Uuid::randomHex()], Context::createDefaultContext())
        );
    }

    public function testCollectedFlipsAreClearedAfterScheduling(): void
    {
        $variantId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchAllKeyValue')
            ->willReturn([$variantId => Uuid::randomHex()]);

        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        $subscriber = new CheapestPriceAvailabilitySubscriber(
            $connection,
            $this->createIndexerRegistry(),
            $messageBus,
            static::createStub(LoggerInterface::class)
        );

        $subscriber->onAvailabilityFlipped(new ProductNoLongerAvailableEvent([$variantId], $context));
        $subscriber->scheduleCheapestPriceUpdate(new ProductStockAlteredEvent([$variantId], $context));

        $subscriber->scheduleCheapestPriceUpdate(new ProductStockAlteredEvent([$variantId], $context));
    }

    public function testUnrelatedStockAlterationKeepsPendingFlips(): void
    {
        $variantId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchAllKeyValue')
            ->willReturn([$variantId => Uuid::randomHex()]);

        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        $subscriber = new CheapestPriceAvailabilitySubscriber(
            $connection,
            $this->createIndexerRegistry(),
            $messageBus,
            static::createStub(LoggerInterface::class)
        );

        $subscriber->onAvailabilityFlipped(new ProductNoLongerAvailableEvent([$variantId], $context));
        $subscriber->scheduleCheapestPriceUpdate(new ProductStockAlteredEvent([Uuid::randomHex()], $context));
        $subscriber->scheduleCheapestPriceUpdate(new ProductStockAlteredEvent([$variantId], $context));
    }

    public function testIndexedProductsAreForgotten(): void
    {
        $variantId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchAllKeyValue');

        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->expects($this->never())->method('dispatch');

        $subscriber = new CheapestPriceAvailabilitySubscriber(
            $connection,
            $this->createIndexerRegistry(),
            $messageBus,
            static::createStub(LoggerInterface::class)
        );

        $subscriber->onAvailabilityFlipped(new ProductBackInStockEvent([$variantId], $context));
        $subscriber->onProductsIndexed(new ProductIndexerEvent([strtoupper($variantId)], $context));
        $subscriber->scheduleCheapestPriceUpdate(new ProductStockAlteredEvent([$variantId], $context));
    }

    public function testResetClearsCollectedFlips(): void
    {
        $variantId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchAllKeyValue');

        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->expects($this->never())->method('dispatch');

        $subscriber = new CheapestPriceAvailabilitySubscriber(
            $connection,
            $this->createIndexerRegistry(),
            $messageBus,
            static::createStub(LoggerInterface::class)
        );

        $subscriber->onAvailabilityFlipped(new ProductNoLongerAvailableEvent([$variantId], $context));
        $subscriber->reset();
        $subscriber->scheduleCheapestPriceUpdate(new ProductStockAlteredEvent([$variantId], $context));
    }

    public function testDoesNotDispatchWhenNoVariantWithAnIndexedPriceMatches(): void
    {
        $variantId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchAllKeyValue')
            ->willReturn([]);

        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->expects($this->never())->method('dispatch');

        $subscriber = new CheapestPriceAvailabilitySubscriber(
            $connection,
            $this->createIndexerRegistry(),
            $messageBus,
            static::createStub(LoggerInterface::class)
        );

        $subscriber->onAvailabilityFlipped(new ProductNoLongerAvailableEvent([$variantId], $context));
        $subscriber->scheduleCheapestPriceUpdate(new ProductStockAlteredEvent([$variantId], $context));
    }

    #[DataProvider('contextsWithoutCheapestPriceIndexing')]
    public function testSchedulesOnceWhenTheContextOptsOutOfCheapestPriceIndexing(Context $context): void
    {
        $variantId = Uuid::randomHex();
        $parentId = Uuid::randomHex();

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn([$variantId => $parentId]);

        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->expects($this->once())
            ->method('dispatch')
            ->with(static::callback(static fn (ProductIndexingMessage $message): bool => $message->getData() === [$parentId, $variantId]
                && $message->allow(ProductIndexer::CHEAPEST_PRICE_UPDATER)
                && !$message->allow(ProductIndexer::STOCK_UPDATER)))
            ->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        $subscriber = new CheapestPriceAvailabilitySubscriber(
            $connection,
            $this->createIndexerRegistry(),
            $messageBus,
            static::createStub(LoggerInterface::class)
        );

        $subscriber->onAvailabilityFlipped(new ProductNoLongerAvailableEvent([$variantId], $context));
        $subscriber->scheduleCheapestPriceUpdate(new ProductStockAlteredEvent([$variantId], $context));
    }

    #[DataProvider('contextsSkippingTheCheapestPriceUpdater')]
    public function testSchedulesForIndexerDrivenFlipsWhenTheRequestSkipsTheCheapestPriceUpdater(Context $context): void
    {
        $variantId = Uuid::randomHex();

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn([$variantId => Uuid::randomHex()]);

        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        $subscriber = new CheapestPriceAvailabilitySubscriber(
            $connection,
            $this->createIndexerRegistry(),
            $messageBus,
            static::createStub(LoggerInterface::class)
        );

        $subscriber->onAvailabilityFlipped(new ProductBackInStockEvent([$variantId], $context));
    }

    public function testSchedulesOnceWhenAnIndexerRunSkippedTheCheapestPriceUpdater(): void
    {
        $variantId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn([$variantId => Uuid::randomHex()]);

        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        $subscriber = new CheapestPriceAvailabilitySubscriber(
            $connection,
            $this->createIndexerRegistry(),
            $messageBus,
            static::createStub(LoggerInterface::class)
        );

        $subscriber->onAvailabilityFlipped(new ProductNoLongerAvailableEvent([$variantId], $context));
        $subscriber->onProductsIndexed(new ProductIndexerEvent([$variantId], $context, [ProductIndexer::CHEAPEST_PRICE_UPDATER]));
        $subscriber->scheduleCheapestPriceUpdate(new ProductStockAlteredEvent([$variantId], $context));
    }

    public function testSkipsTheOtherUpdatersWhenADecoratedIndexerReturnsNoOptions(): void
    {
        $variantId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn([$variantId => Uuid::randomHex()]);

        $dispatched = null;
        $messageBus = $this->createMock(MessageBusInterface::class);
        $messageBus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(static function (object $message) use (&$dispatched): Envelope {
                $dispatched = $message;

                return new Envelope($message);
            });

        $subscriber = new CheapestPriceAvailabilitySubscriber(
            $connection,
            $this->createIndexerRegistry([]),
            $messageBus,
            static::createStub(LoggerInterface::class)
        );

        $subscriber->onAvailabilityFlipped(new ProductNoLongerAvailableEvent([$variantId], $context));
        $subscriber->scheduleCheapestPriceUpdate(new ProductStockAlteredEvent([$variantId], $context));

        static::assertInstanceOf(ProductIndexingMessage::class, $dispatched);
        static::assertSame(
            [ProductIndexer::CHEAPEST_PRICE_UPDATER],
            array_values(array_filter(self::PRODUCT_INDEXER_OPTIONS, $dispatched->allow(...)))
        );
    }

    public function testLogsInsteadOfThrowingWhenTheMessageCannotBeDispatched(): void
    {
        $variantId = Uuid::randomHex();
        $context = Context::createDefaultContext();
        $exception = new TransportException('Queue is unreachable');

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn([$variantId => Uuid::randomHex()]);

        $messageBus = static::createStub(MessageBusInterface::class);
        $messageBus->method('dispatch')->willThrowException($exception);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(static::isString(), ['productIds' => [$variantId], 'exception' => $exception]);

        $subscriber = new CheapestPriceAvailabilitySubscriber(
            $connection,
            $this->createIndexerRegistry(),
            $messageBus,
            $logger
        );

        $subscriber->onAvailabilityFlipped(new ProductNoLongerAvailableEvent([$variantId], $context));
        $subscriber->scheduleCheapestPriceUpdate(new ProductStockAlteredEvent([$variantId], $context));
    }

    /**
     * @return iterable<string, array{Context}>
     */
    public static function contextsWithoutCheapestPriceIndexing(): iterable
    {
        $disabled = Context::createDefaultContext();
        $disabled->addState(EntityIndexerRegistry::DISABLE_INDEXING);
        yield 'indexing disabled' => [$disabled];

        yield from self::contextsSkippingTheCheapestPriceUpdater();
    }

    /**
     * @return iterable<string, array{Context}>
     */
    public static function contextsSkippingTheCheapestPriceUpdater(): iterable
    {
        $skipped = Context::createDefaultContext();
        $skipped->addExtension(
            EntityIndexerRegistry::EXTENSION_INDEXER_SKIP,
            new ArrayEntity(['skips' => [ProductIndexer::CHEAPEST_PRICE_UPDATER]])
        );
        yield 'cheapest price updater skipped' => [$skipped];

        $only = Context::createDefaultContext();
        $only->addExtension(
            EntityIndexerRegistry::EXTENSION_INDEXER_ONLY,
            new ArrayEntity(['onlies' => [ProductIndexer::STOCK_UPDATER]])
        );
        yield 'only other updaters allowed' => [$only];
    }

    /**
     * @param list<string> $options
     */
    private function createIndexerRegistry(array $options = self::PRODUCT_INDEXER_OPTIONS): EntityIndexerRegistry
    {
        $productIndexer = static::createStub(ProductIndexer::class);
        $productIndexer->method('getName')->willReturn('product.indexer');
        $productIndexer->method('getOptions')->willReturn($options);

        return new EntityIndexerRegistry(
            [$productIndexer],
            static::createStub(MessageBusInterface::class),
            static::createStub(EventDispatcherInterface::class),
            static::createStub(IndexerMetricsInstrumentor::class)
        );
    }
}
