<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\DataAbstractionLayer;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\DataAbstractionLayer\CheapestPriceUpdater;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductCategoryDenormalizer;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexer;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexingMessage;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductStreamUpdater;
use Shopware\Core\Content\Product\DataAbstractionLayer\RatingAverageUpdater;
use Shopware\Core\Content\Product\DataAbstractionLayer\SearchKeywordUpdater;
use Shopware\Core\Content\Product\DataAbstractionLayer\StatesUpdater;
use Shopware\Core\Content\Product\DataAbstractionLayer\VariantListingUpdater;
use Shopware\Core\Content\Product\Events\ProductIndexerEvent;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\Stock\AbstractStockStorage;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\IterableQuery;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\IteratorFactory;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\ChildCountUpdater;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\InheritanceUpdater;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\ManyToManyIdFieldUpdater;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\Telemetry\IndexerMetricsInstrumentor;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\MessageBus\CollectingMessageBus;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ProductIndexer::class)]
class ProductIndexerTest extends TestCase
{
    /**
     * @param positive-int $batchSize
     * @param list<int> $expectedSizes
     */
    #[DataProvider('writtenProductBatchCases')]
    public function testUpdateChunksWrittenProducts(int $batchSize, int $count, array $expectedSizes): void
    {
        $ids = array_map(static fn (): string => Uuid::randomHex(), range(1, $count));
        $context = Context::createDefaultContext();
        $event = new EntityWrittenContainerEvent($context, new NestedEventCollection([
            new EntityWrittenEvent(ProductDefinition::ENTITY_NAME, array_map(
                static fn (string $id): EntityWriteResult => new EntityWriteResult($id, [], ProductDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_UPDATE),
                $ids
            ), $context),
        ]), []);
        $bus = new CollectingMessageBus();
        $indexer = $this->createIndexer(static::createStub(Connection::class), static::createStub(AbstractStockStorage::class), indexingBatchSize: $batchSize, messageBus: $bus);

        $returned = $indexer->update($event);

        static::assertNotNull($returned);
        $messages = [$returned];
        foreach ($bus->getMessages() as $envelope) {
            $message = $envelope->getMessage();
            static::assertInstanceOf(ProductIndexingMessage::class, $message);
            $messages[] = $message;
        }
        $sizes = [];
        $indexed = [];
        foreach ($messages as $message) {
            $data = $message->getData();
            static::assertIsArray($data);
            $sizes[] = \count($data);
            $indexed = [...$indexed, ...$data];
            static::assertContains(ProductIndexer::INHERITANCE_UPDATER, $message->getSkip());
            static::assertContains(ProductIndexer::STOCK_UPDATER, $message->getSkip());
        }
        static::assertSame($expectedSizes, $sizes);
        static::assertSame($ids, $indexed);
    }

    public static function writtenProductBatchCases(): \Generator
    {
        yield 'new default' => [ProductIndexer::DEFAULT_INDEXING_BATCH_SIZE, 501, [500, 1]];
        yield 'custom size' => [3, 7, [3, 3, 1]];
        yield 'single ID messages' => [1, 3, [1, 1, 1]];
        yield 'previous default can be restored' => [50, 51, [50, 1]];
    }

    /**
     * @param positive-int $batchSize
     * @param list<int> $expectedQueuedSizes
     */
    #[DataProvider('relatedProductBatchCases')]
    public function testUpdateChunksRelatedProducts(int $batchSize, int $childCount, int $returnedSize, array $expectedQueuedSizes): void
    {
        $parent = Uuid::randomHex();
        $children = array_map(static fn (): string => Uuid::randomHex(), range(1, $childCount));
        $connection = static::createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn($children, []);
        $bus = new CollectingMessageBus();
        $indexer = $this->createIndexer($connection, static::createStub(AbstractStockStorage::class), indexingBatchSize: $batchSize, messageBus: $bus);

        $returned = $indexer->update($this->writtenEvent(Context::createDefaultContext(), $parent));

        static::assertNotNull($returned);
        $data = $returned->getData();
        static::assertIsArray($data);
        static::assertCount($returnedSize, $data);
        $sizes = [];
        foreach ($bus->getMessages() as $envelope) {
            $message = $envelope->getMessage();
            static::assertInstanceOf(ProductIndexingMessage::class, $message);
            $chunk = $message->getData();
            static::assertIsArray($chunk);
            $sizes[] = \count($chunk);
            $data = [...$data, ...$chunk];
            static::assertNotContains(ProductIndexer::INHERITANCE_UPDATER, $message->getSkip());
            static::assertNotContains(ProductIndexer::STOCK_UPDATER, $message->getSkip());
        }
        static::assertSame($expectedQueuedSizes, $sizes);
        static::assertEqualsCanonicalizing([$parent, ...$children], array_values($data));
    }

    public static function relatedProductBatchCases(): \Generator
    {
        yield 'related products use the configured chunks' => [3, 5, 1, [3, 2]];
        yield 'small families stay inline' => [4, 2, 3, []];
        yield 'families at the boundary stay queued' => [3, 2, 1, [2]];
        yield 'single ID related messages' => [1, 2, 1, [1, 1]];
    }

    public function testHandleMarksTheIndexerEventOfAFullIndexingRun(): void
    {
        $events = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(ProductIndexerEvent::class, static function (ProductIndexerEvent $event) use (&$events): void {
            $events[] = $event;
        });

        $message = new ProductIndexingMessage([Uuid::randomHex()], null, Context::createDefaultContext());
        $message->isFullIndexing = true;

        $this->createIndexer(static::createStub(Connection::class), static::createStub(AbstractStockStorage::class), $dispatcher)->handle($message);

        static::assertCount(1, $events);
        static::assertTrue($events[0]->isFullIndexing);
    }

    public function testIterateMarksItsMessagesAsAFullIndexingRun(): void
    {
        $ids = [Uuid::randomHex(), Uuid::randomHex()];

        $iterator = static::createStub(IterableQuery::class);
        $iterator->method('fetch')->willReturn($ids);
        $iterator->method('getOffset')->willReturn(['offset' => 2]);

        $iteratorFactory = static::createStub(IteratorFactory::class);
        $iteratorFactory->method('createIndexingIterator')->willReturn($iterator);

        $message = $this->createIndexer(static::createStub(Connection::class), static::createStub(AbstractStockStorage::class), iteratorFactory: $iteratorFactory)->iterate(null);

        static::assertInstanceOf(ProductIndexingMessage::class, $message);
        static::assertSame($ids, $message->getData());
        static::assertTrue($message->isFullIndexing);
    }

    public function testUpdateSkipChildCountUpdater(): void
    {
        $context = Context::createDefaultContext();
        $writtenEvent = $this->writtenEvent($context, Uuid::randomHex());
        $writtenEvent->setCloned(true);

        $indexer = $this->createIndexer(static::createStub(Connection::class), static::createStub(AbstractStockStorage::class));

        $message = $indexer->update($writtenEvent);
        static::assertNotNull($message);
        static::assertContains(ProductIndexer::CHILD_COUNT_UPDATER, $message->getSkip());
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('inheritedFieldChangeProvider')]
    public function testUpdateRecalculatesVariantsThatInheritTheChangedField(array $payload): void
    {
        $parentId = Uuid::randomHex();
        $inheritingVariantId = Uuid::randomHex();
        $variantWithOwnValuesId = Uuid::randomHex();

        $connection = static::createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn(
            [$inheritingVariantId, $variantWithOwnValuesId], // variants of the written products
            [], // parents of the written products
            [$inheritingVariantId], // variants inheriting `isCloseout` or `minPurchase`
        );

        $context = Context::createDefaultContext();
        $stockStorage = static::createMock(AbstractStockStorage::class);
        $stockStorage->expects($this->once())->method('index')->with([$parentId, $inheritingVariantId], $context);

        $this->createIndexer($connection, $stockStorage)->update($this->writtenEvent($context, $parentId, $payload));
    }

    public static function inheritedFieldChangeProvider(): \Generator
    {
        yield 'closeout switched off on the parent' => [['isCloseout' => false]];
        yield 'min. purchase raised on the parent' => [['minPurchase' => 2]];
    }

    public function testUpdateSkipsTheVariantLookupWhenNoWrittenProductHasVariants(): void
    {
        $productId = Uuid::randomHex();

        $connection = static::createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn(
            [], // variants of the written products
            [], // parents of the written products
            [Uuid::randomHex()], // what the variant lookup would return
        );

        $context = Context::createDefaultContext();
        $stockStorage = static::createMock(AbstractStockStorage::class);
        $stockStorage->expects($this->once())->method('index')->with([$productId], $context);

        $this->createIndexer($connection, $stockStorage)->update($this->writtenEvent($context, $productId, ['isCloseout' => false]));
    }

    public function testUpdateSkipsTheVariantLookupForStockOnlyChanges(): void
    {
        $parentId = Uuid::randomHex();
        $variantId = Uuid::randomHex();

        $connection = static::createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn(
            [$variantId], // variants of the written products
            [], // parents of the written products
            [$variantId], // what the variant lookup would return
        );

        $context = Context::createDefaultContext();
        $stockStorage = static::createMock(AbstractStockStorage::class);
        $stockStorage->expects($this->once())->method('index')->with([$parentId], $context);

        $this->createIndexer($connection, $stockStorage)->update($this->writtenEvent($context, $parentId, ['stock' => 0]));
    }

    public function testOnlySelectedUpdatersRunForSeparatelyQueuedVariantsAndWrittenProducts(): void
    {
        $variants = array_map(static fn (): string => Uuid::randomHex(), range(1, 50));
        $connection = static::createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn($variants, []);
        $context = Context::createDefaultContext();
        $context->addExtension(EntityIndexerRegistry::EXTENSION_INDEXER_ONLY, new ArrayEntity(['onlies' => [ProductIndexer::RATING_AVERAGE_UPDATER]]));

        $decorator = static::createStub(ProductIndexer::class);
        $decorator->method('getOptions')->willReturn([ProductIndexer::RATING_AVERAGE_UPDATER, ProductIndexer::STREAM_UPDATER, 'product.plugin']);
        $decorator->method('getName')->willReturn('product.indexer');
        $registry = new EntityIndexerRegistry(
            [$decorator],
            static::createStub(MessageBusInterface::class),
            static::createStub(EventDispatcher::class),
            static::createStub(IndexerMetricsInstrumentor::class),
        );
        $writes = array_map(static fn (): EntityWriteResult => new EntityWriteResult(Uuid::randomHex(), [], ProductDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_UPDATE), range(1, 51));
        $event = new EntityWrittenContainerEvent($context, new NestedEventCollection([
            new EntityWrittenEvent(ProductDefinition::ENTITY_NAME, $writes, $context),
        ]), []);

        $batches = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->exactly(2))->method('dispatch')->willReturnCallback(static function (ProductIndexingMessage $message) use (&$batches): Envelope {
            $batches[] = $message->getData();
            static::assertTrue($message->allow(ProductIndexer::RATING_AVERAGE_UPDATER));
            static::assertFalse($message->allow(ProductIndexer::STREAM_UPDATER));
            static::assertFalse($message->allow('product.plugin'));

            return new Envelope($message);
        });

        $indexer = $this->createIndexer($connection, static::createStub(AbstractStockStorage::class), indexingBatchSize: 50, messageBus: $bus, registry: $registry);
        $indexer->update($event);
        static::assertSame([$variants, [$writes[50]->getPrimaryKey()]], $batches);
    }

    /**
     * @param positive-int $indexingBatchSize
     */
    private function createIndexer(
        Connection $connection,
        AbstractStockStorage $stockStorage,
        ?EventDispatcher $eventDispatcher = null,
        ?IteratorFactory $iteratorFactory = null,
        int $indexingBatchSize = ProductIndexer::DEFAULT_INDEXING_BATCH_SIZE,
        ?MessageBusInterface $messageBus = null,
        ?EntityIndexerRegistry $registry = null,
    ): ProductIndexer {
        return new ProductIndexer(
            $iteratorFactory ?? static::createStub(IteratorFactory::class),
            static::createStub(EntityRepository::class),
            $connection,
            static::createStub(VariantListingUpdater::class),
            static::createStub(ProductCategoryDenormalizer::class),
            static::createStub(InheritanceUpdater::class),
            static::createStub(RatingAverageUpdater::class),
            static::createStub(SearchKeywordUpdater::class),
            static::createStub(ChildCountUpdater::class),
            static::createStub(ManyToManyIdFieldUpdater::class),
            $stockStorage,
            $eventDispatcher ?? static::createStub(EventDispatcher::class),
            static::createStub(CheapestPriceUpdater::class),
            static::createStub(ProductStreamUpdater::class),
            $messageBus ?? static::createStub(MessageBusInterface::class),
            Feature::isActive('v6.8.0.0') ? null : static::createStub(StatesUpdater::class),
            new NativeClock(),
            $registry ?? static::createStub(EntityIndexerRegistry::class),
            $indexingBatchSize,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writtenEvent(Context $context, string $productId, array $payload = []): EntityWrittenContainerEvent
    {
        return new EntityWrittenContainerEvent($context, new NestedEventCollection([
            new EntityWrittenEvent(
                ProductDefinition::ENTITY_NAME,
                [new EntityWriteResult($productId, $payload, ProductDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_UPDATE)],
                $context
            ),
        ]), []);
    }
}
