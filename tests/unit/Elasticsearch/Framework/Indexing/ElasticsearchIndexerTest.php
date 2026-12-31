<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Framework\Indexing;

use Doctrine\DBAL\Connection;
use OpenSearch\Client;
use OpenSearch\Namespaces\IndicesNamespace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\IterableQuery;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\Common\IteratorFactory;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Elasticsearch\ElasticsearchException;
use Shopware\Elasticsearch\Framework\AbstractElasticsearchDefinition;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Shopware\Elasticsearch\Framework\ElasticsearchRegistry;
use Shopware\Elasticsearch\Framework\Indexing\ElasticsearchIndexer;
use Shopware\Elasticsearch\Framework\Indexing\ElasticsearchIndexingMessage;
use Shopware\Elasticsearch\Framework\Indexing\Event\ElasticsearchIndexingFinishedEvent;
use Shopware\Elasticsearch\Framework\Indexing\Event\ElasticsearchIndexIteratorEvent;
use Shopware\Elasticsearch\Framework\Indexing\IndexCreator;
use Shopware\Elasticsearch\Framework\Indexing\IndexerOffset;
use Shopware\Elasticsearch\Framework\Indexing\IndexingDto;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ElasticsearchIndexer::class)]
class ElasticsearchIndexerTest extends TestCase
{
    private Connection&Stub $connection;

    private ElasticsearchHelper&Stub $helper;

    private ElasticsearchRegistry $registry;

    private IndexCreator&Stub $indexCreator;

    private IteratorFactory&Stub $iteratorFactory;

    private Client&Stub $client;

    private IndicesNamespace&Stub $indices;

    private EventDispatcherInterface&Stub $eventDispatcher;

    protected function setUp(): void
    {
        $this->connection = static::createStub(Connection::class);
        $this->helper = static::createStub(ElasticsearchHelper::class);
        $this->registry = new ElasticsearchRegistry([$this->createDefinition('product')]);
        $this->indexCreator = static::createStub(IndexCreator::class);
        $this->iteratorFactory = static::createStub(IteratorFactory::class);
        $this->client = static::createStub(Client::class);
        $this->eventDispatcher = static::createStub(EventDispatcherInterface::class);

        $this->helper->method('allowIndexing')->willReturn(true);

        $this->indices = static::createStub(IndicesNamespace::class);
        $this->client->method('indices')->willReturn($this->indices);

        parent::setUp();
    }

    /**
     * @param list<list<string>> $batches
     */
    #[DataProvider('indexingBatches')]
    public function testIterateMessagesPreservesProductsAndMarksOnlyTheLastBatch(array $batches): void
    {
        $query = static::createStub(IterableQuery::class);
        $query->method('fetch')->willReturnOnConsecutiveCalls(...[...$batches, []]);
        $this->iteratorFactory->method('createIterator')->willReturn($query);

        $messages = iterator_to_array($this->getIndexer()->iterateMessages(['product']));

        static::assertCount(\count($batches), $messages);
        foreach ($messages as $position => $message) {
            static::assertSame($batches[$position], $message->getData()->getIds());
            static::assertSame($position === array_key_last($batches), $message->isLastMessage());
        }
    }

    /**
     * @return iterable<string, array{list<list<string>>}>
     */
    public static function indexingBatches(): iterable
    {
        yield 'empty index' => [[]];
        yield 'single batch' => [[['product-a', 'product-b']]];
        yield 'multiple batches' => [[['product-a'], ['product-b'], ['product-c']]];
    }

    public function testIterateMessagesYieldsBeforeReadingTheWholeCatalog(): void
    {
        $catalog = new \ArrayIterator([['product-a'], ['product-b']]);
        $query = static::createStub(IterableQuery::class);
        $query->method('fetch')->willReturnCallback(static function () use ($catalog): array {
            if (!$catalog->valid()) {
                throw new \RuntimeException('Later catalog read failed');
            }

            $batch = $catalog->current();
            $catalog->next();

            return $batch;
        });
        $this->iteratorFactory->method('createIterator')->willReturn($query);

        $messages = $this->getIndexer()->iterateMessages(['product']);

        static::assertSame(['product-a'], $messages->current()->getData()->getIds());
        static::assertFalse($messages->current()->isLastMessage());
        $this->expectExceptionObject(new \RuntimeException('Later catalog read failed'));
        $messages->next();
    }

    public function testIterateESDisabled(): void
    {
        $this->helper = static::createStub(ElasticsearchHelper::class);
        $indexer = $this->getIndexer();

        static::assertNull($indexer->iterate(), 'Iterate should return null if es is disabled');
    }

    public function testCreateIndicesDoesNothingWhenIndexingIsDisabled(): void
    {
        $this->helper = static::createStub(ElasticsearchHelper::class);

        $indexCreator = $this->createMock(IndexCreator::class);
        $indexCreator->expects($this->never())->method('createIndex');

        $indexer = $this->getIndexer(indexCreator: $indexCreator);
        $indexer->createIndices();
    }

    public function testCreateIndicesCreatesEmptyIndexStructure(): void
    {
        $indexCreator = $this->createMock(IndexCreator::class);
        $indexCreator->expects($this->once())->method('createIndex');

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('insert');

        $indexer = $this->getIndexer(connection: $connection, indexCreator: $indexCreator);
        $indexer->createIndices();
    }

    public function testIterateTillLastMsgCreatesIndices(): void
    {
        $indexCreator = $this->createMock(IndexCreator::class);
        $indexCreator
            ->expects($this->once())
            ->method('createIndex');

        $indexer = $this->getIndexer(indexCreator: $indexCreator);

        $msg = $indexer->iterate();

        static::assertNull($msg);
    }

    public function testIterateTillLastMsgCreatesIndicesAndIndexTaskInDB(): void
    {
        $iterator = $this->createMock(IterableQuery::class);
        $iterator->expects($this->once())->method('fetchCount')->willReturn(100);
        $this->iteratorFactory->method('createIterator')->willReturn($iterator);

        $task = [];
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('insert')
            ->willReturnCallback(static function (string $table, array $data) use (&$task): int {
                $task = $data;

                return 1;
            });

        $indexCreator = $this->createMock(IndexCreator::class);
        $indexCreator
            ->expects($this->once())
            ->method('createIndex');

        $indexer = $this->getIndexer(connection: $connection, indexCreator: $indexCreator);

        $msg = $indexer->iterate();

        static::assertNull($msg);
        static::assertSame(100, $task['`doc_count`']);
        static::assertSame(100, $task['`total_count`']);
    }

    public function testIterateWithMessage(): void
    {
        $eventDispatcher = new EventDispatcher();
        $eventDispatched = false;

        $query = static::createStub(IterableQuery::class);
        $query->method('fetch')->willReturn(['1', '2']);

        $this->iteratorFactory
            ->method('createIterator')
            ->willReturn($query);

        $eventDispatcher->addListener(ElasticsearchIndexIteratorEvent::class, static function (ElasticsearchIndexIteratorEvent $event) use (&$eventDispatched, $query): void {
            $eventDispatched = true;
            static::assertSame($query, $event->iterator);
        });

        $indexer = $this->getIndexer(eventDispatcher: $eventDispatcher);

        $offset = new IndexerOffset(['product'], null);

        $msg = $indexer->iterate($offset);

        static::assertInstanceOf(ElasticsearchIndexingMessage::class, $msg);
        static::assertSame(Defaults::LANGUAGE_SYSTEM, $msg->getContext()->getLanguageId());
        static::assertSame(['1', '2'], $msg->getData()->getIds());
        static::assertTrue($eventDispatched);
    }

    public function testIterateWithUnknownDefinition(): void
    {
        $indexer = $this->getIndexer();

        $query = static::createStub(IterableQuery::class);
        $query->method('fetch')->willReturn(['1', '2']);

        $this->iteratorFactory
            ->method('createIterator')
            ->willReturn($query);

        $offset = new IndexerOffset(['foo'], null);

        $this->expectExceptionObject(ElasticsearchException::definitionNotFound('foo'));

        $indexer->iterate($offset);
    }

    public function testIterateWithMessageMultipleDefinitions(): void
    {
        $this->registry = new ElasticsearchRegistry([
            $this->createDefinition('product'),
            $this->createDefinition('category'),
        ]);

        $indexer = $this->getIndexer();

        $msg = $indexer->iterate();

        static::assertNull($msg);
    }

    public function testUpdateIdsESDisabled(): void
    {
        $helper = $this->createMock(ElasticsearchHelper::class);
        $helper
            ->expects($this->never())
            ->method('getIndexName');

        $indexer = $this->getIndexer(helper: $helper);

        $indexer->updateIds(static::createStub(EntityDefinition::class), ['1', '2']);
    }

    public function testUpdateIdsSendsOneBulkRequestToTheAlias(): void
    {
        $id = Uuid::randomHex();
        $productDefinition = $this->registerProductDefinition($id);

        $helper = $this->createMock(ElasticsearchHelper::class);
        $helper->expects($this->once())->method('allowIndexing')->willReturn(true);
        $helper->method('getIndexName')->willReturn('sw_product');

        $client = $this->createMock(Client::class);
        $client->expects($this->never())->method('indices');
        $client->expects($this->once())
            ->method('bulk')
            ->with([
                'index' => 'sw_product',
                'body' => [
                    ['index' => ['_id' => $id]],
                    ['id' => $id],
                ],
                'refresh' => true,
                'require_alias' => true,
            ])
            ->willReturn(['errors' => false, 'items' => []]);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('executeStatement');

        $indexer = $this->getIndexer(connection: $connection, helper: $helper, client: $client);

        $indexer->updateIds($productDefinition->getEntityDefinition(), [$id]);
    }

    public function testUpdateIdsCreatesTheIndicesWhenTheAliasIsMissing(): void
    {
        $id = Uuid::randomHex();
        $productDefinition = $this->registerProductDefinition($id);

        $indexCreator = $this->createMock(IndexCreator::class);
        $indexCreator
            ->expects($this->once())
            ->method('createIndex');

        $client = $this->createMock(Client::class);
        $client->expects($this->exactly(2))
            ->method('bulk')
            ->with(static::callback(static fn (array $arguments): bool => $arguments['require_alias'] === true))
            ->willReturnOnConsecutiveCalls(
                [
                    'errors' => true,
                    'items' => [
                        [
                            'index' => [
                                '_id' => $id,
                                '_index' => 'sw_product',
                                'status' => 404,
                                'error' => [
                                    'type' => 'index_not_found_exception',
                                    'reason' => 'no such index [sw_product] and [require_alias] request flag is [true] and [sw_product] is not an alias',
                                ],
                            ],
                        ],
                    ],
                ],
                ['errors' => false, 'items' => []],
            );

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('insert');

        $helper = $this->createMock(ElasticsearchHelper::class);
        $helper->method('allowIndexing')->willReturn(true);
        $helper->expects($this->never())->method('logAndThrowException');

        $indexer = $this->getIndexer(connection: $connection, helper: $helper, indexCreator: $indexCreator, client: $client);

        $indexer->updateIds($productDefinition->getEntityDefinition(), [$id]);
    }

    public function testUpdateIdsSkipsEntitiesWithoutASearchIndex(): void
    {
        $helper = $this->createMock(ElasticsearchHelper::class);
        $helper->method('allowIndexing')->willReturn(true);
        $helper->expects($this->never())->method('logAndThrowException');

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('executeStatement');

        $indexCreator = $this->createMock(IndexCreator::class);
        $indexCreator->expects($this->never())->method('createIndex');

        $client = $this->createMock(Client::class);
        $client->expects($this->never())->method('indices');
        $client->expects($this->never())->method('bulk');

        $indexer = $this->getIndexer(connection: $connection, helper: $helper, indexCreator: $indexCreator, client: $client);

        $indexer->updateIds($this->createDefinition('unknown')->getEntityDefinition(), [Uuid::randomHex()]);
    }

    public function testUpdateIdsReportsOtherBulkErrorsWithoutCreatingIndices(): void
    {
        $id = Uuid::randomHex();
        $productDefinition = $this->registerProductDefinition($id);

        $indexCreator = $this->createMock(IndexCreator::class);
        $indexCreator->expects($this->never())->method('createIndex');

        $this->client->method('bulk')->willReturn([
            'errors' => true,
            'items' => [
                [
                    'index' => [
                        '_id' => $id,
                        '_index' => 'sw_product_1',
                        'status' => 400,
                        'error' => [
                            'type' => 'mapper_parsing_exception',
                            'reason' => 'failed to parse',
                        ],
                    ],
                ],
            ],
        ]);

        $helper = $this->createMock(ElasticsearchHelper::class);
        $helper->method('allowIndexing')->willReturn(true);
        $helper->expects($this->once())->method('logAndThrowException')->with(ElasticsearchException::indexingError([
            [
                'index' => 'sw_product_1',
                'id' => $id,
                'type' => 'mapper_parsing_exception',
                'reason' => 'failed to parse',
            ],
        ]));

        $indexer = $this->getIndexer(helper: $helper, indexCreator: $indexCreator);

        $indexer->updateIds($productDefinition->getEntityDefinition(), [$id]);
    }

    public function testHandleESDisabled(): void
    {
        $helper = static::createStub(ElasticsearchHelper::class);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('executeStatement');

        $indexer = $this->getIndexer(connection: $connection, helper: $helper);

        $indexer(new ElasticsearchIndexingMessage(new IndexingDto([Uuid::randomHex()], 'foo', 'not_existing'), null, Context::createDefaultContext()));
    }

    public function testHandleIndexingInvalidDefinition(): void
    {
        $message = new ElasticsearchIndexingMessage(
            new IndexingDto([Uuid::randomHex()], 'foo', 'not_existing'),
            null,
            Context::createDefaultContext()
        );

        $this->indices
            ->method('exists')->willReturn(true);

        $indexer = $this->getIndexer();

        $this->expectExceptionObject(ElasticsearchException::definitionNotFound('not_existing'));

        $indexer($message);
    }

    public function testHandleIndexingNoIds(): void
    {
        $message = new ElasticsearchIndexingMessage(
            new IndexingDto([], 'foo', 'product'),
            null,
            Context::createDefaultContext()
        );

        $this->indices
            ->method('exists')->willReturn(true);

        $indexer = $this->getIndexer();

        $this->expectExceptionObject(ElasticsearchException::emptyIndexingRequest());

        $indexer($message);
    }

    public function testHandleIndexing(): void
    {
        $productDefinition = $this->createDefinition('product');
        $productDefinition->method('fetch')
            ->willReturn([
                [
                    'id' => '1',
                    'name' => 'foo',
                    'description' => 'bar',
                    'price' => 10,
                    'stock' => 100,
                    'manufacturer' => [
                        'id' => '1',
                        'name' => 'foo',
                    ],
                ],
            ]);

        $this->registry = new ElasticsearchRegistry([$productDefinition]);

        $message = new ElasticsearchIndexingMessage(
            new IndexingDto([Uuid::randomHex()], 'foo', 'product'),
            null,
            Context::createDefaultContext()
        );

        $this->indices
            ->method('exists')->willReturn(true);

        $calls = [];

        $client = $this->createMock(Client::class);
        $client->method('indices')->willReturn($this->indices);
        $client->expects($this->once())
            ->method('bulk')
            ->willReturnCallback(static function () use (&$calls): array {
                $calls[] = 'bulk';

                return ['errors' => false, 'items' => []];
            });

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('executeStatement')
            ->with(
                'UPDATE elasticsearch_index_task SET `doc_count` = `doc_count` - :idCount WHERE `index` = :index',
                ['idCount' => 1, 'index' => 'foo']
            )
            ->willReturnCallback(static function () use (&$calls): int {
                $calls[] = 'decrement';

                return 1;
            });

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects($this->once())
            ->method('dispatch')
            ->with(static::isInstanceOf(ElasticsearchIndexingFinishedEvent::class))
            ->willReturnCallback(static function (object $event) use (&$calls): object {
                $calls[] = 'finished';

                return $event;
            });

        $message->markAsLastMessage();

        $indexer = $this->getIndexer(eventDispatcher: $eventDispatcher, connection: $connection, client: $client);

        $indexer($message);

        static::assertSame(['bulk', 'decrement', 'finished'], $calls);
    }

    public function testHandleIndexingFails(): void
    {
        $message = new ElasticsearchIndexingMessage(
            new IndexingDto([Uuid::randomHex()], 'foo', 'product'),
            null,
            Context::createDefaultContext()
        );

        $this->client->method('bulk')
            ->willReturn([
                'errors' => true,
                'items' => [
                    [
                        'index' => [
                            '_id' => '1',
                            '_index' => 'foo',
                            'status' => 200,
                        ],
                    ],
                    [
                        'index' => [
                            '_id' => '1',
                            '_index' => 'foo',
                            'status' => 400,
                            'error' => [
                                'type' => 'mapper_parsing_exception',
                                'reason' => 'failed to parse',
                            ],
                        ],
                    ],
                ],
            ]);

        $this->indices
            ->method('exists')->willReturn(true);

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($this->once())
            ->method('error')
            ->with('failed to parse');

        $helper = $this->createMock(ElasticsearchHelper::class);
        $helper->method('allowIndexing')->willReturn(true);
        $helper->expects($this->once())->method('logAndThrowException')->with(ElasticsearchException::indexingError([
            [
                'index' => 'foo',
                'id' => '1',
                'type' => 'mapper_parsing_exception',
                'reason' => 'failed to parse',
            ],
        ]));

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('executeStatement');

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects($this->never())->method('dispatch');

        $message->markAsLastMessage();

        $indexer = $this->getIndexer($logger, $eventDispatcher, $connection, $helper);

        $indexer($message);
    }

    public function testIterateWithProductEntity(): void
    {
        $eventDispatched = false;
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(ElasticsearchIndexIteratorEvent::class, static function () use (&$eventDispatched): void {
            $eventDispatched = true;
        });

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('insert')
            ->with('elasticsearch_index_task');

        $indexer = $this->getIndexer(eventDispatcher: $eventDispatcher, connection: $connection);

        $entities = ['product'];

        $indexer->iterate(null, $entities);
        static::assertTrue($eventDispatched);
    }

    public function testIterateWithProductAndCategoryEntities(): void
    {
        $this->registry = new ElasticsearchRegistry([
            $this->createDefinition('product'),
            $this->createDefinition('category'),
        ]);

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->exactly(2))
            ->method('insert')
            ->with('elasticsearch_index_task');

        $indexer = $this->getIndexer(connection: $connection);

        $entities = ['product', 'category'];

        $indexer->iterate(null, $entities);
    }

    public function testIterateWithEntitiesOnlyRebuildsTheirIndices(): void
    {
        $this->registry = new ElasticsearchRegistry([
            $this->createDefinition('product'),
            $this->createDefinition('category'),
        ]);

        $indexCreator = $this->createMock(IndexCreator::class);
        $indexCreator
            ->expects($this->once())
            ->method('createIndex')
            ->with(static::callback(static fn (AbstractElasticsearchDefinition $definition): bool => $definition->getEntityDefinition()->getEntityName() === 'product'));

        $indexer = $this->getIndexer(indexCreator: $indexCreator);

        $indexer->iterate(null, ['product']);
    }

    public function testIterateWithoutEntitiesRebuildsAllIndices(): void
    {
        $this->registry = new ElasticsearchRegistry([
            $this->createDefinition('product'),
            $this->createDefinition('category'),
        ]);

        $indexCreator = $this->createMock(IndexCreator::class);
        $indexCreator
            ->expects($this->exactly(2))
            ->method('createIndex');

        $indexer = $this->getIndexer(indexCreator: $indexCreator);

        $indexer->iterate();
    }

    public function testIterateLogErrorForInvalidEntity(): void
    {
        $logger = static::createStub(LoggerInterface::class);

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('insert')
            ->with('elasticsearch_index_task');

        $helper = $this->createMock(ElasticsearchHelper::class);
        $helper->method('allowIndexing')->willReturn(true);
        $helper->expects($this->once())->method('logAndThrowException')->with(ElasticsearchException::definitionNotFound('category'));

        $indexer = $this->getIndexer($logger, connection: $connection, helper: $helper);

        $entities = ['product', 'category'];

        $indexer->iterate(null, $entities);
    }

    public function testIterateWithOnlyInvalidEntitiesReturnsNull(): void
    {
        $helper = $this->createMock(ElasticsearchHelper::class);
        $helper->method('allowIndexing')->willReturn(true);
        $helper->expects($this->once())->method('logAndThrowException')->with(ElasticsearchException::definitionNotFound('swag_removed'));

        $indexer = $this->getIndexer(helper: $helper);

        static::assertNull($indexer->iterate(null, ['swag_removed']));
    }

    private function getIndexer(?LoggerInterface $logger = null, ?EventDispatcherInterface $eventDispatcher = null, ?Connection $connection = null, ?ElasticsearchHelper $helper = null, ?IndexCreator $indexCreator = null, ?Client $client = null): ElasticsearchIndexer
    {
        $logger ??= new NullLogger();
        $eventDispatcher ??= $this->eventDispatcher;
        $connection ??= $this->connection;
        $helper ??= $this->helper;
        $indexCreator ??= $this->indexCreator;
        $client ??= $this->client;

        return new ElasticsearchIndexer(
            $connection,
            $helper,
            $this->registry,
            $indexCreator,
            $this->iteratorFactory,
            $client,
            $logger,
            $eventDispatcher,
            1,
            new NativeClock(),
            true
        );
    }

    private function registerProductDefinition(string $id): AbstractElasticsearchDefinition
    {
        $productDefinition = $this->createDefinition('product');
        $productDefinition->method('fetch')->willReturn([$id => ['id' => $id]]);

        $this->registry = new ElasticsearchRegistry([$productDefinition]);

        return $productDefinition;
    }

    /**
     * @return AbstractElasticsearchDefinition&Stub
     */
    private function createDefinition(string $name): AbstractElasticsearchDefinition
    {
        $es = static::createStub(AbstractElasticsearchDefinition::class);

        $definition = static::createStub(EntityDefinition::class);
        $definition->method('getEntityName')->willReturn($name);

        $es->method('getEntityDefinition')->willReturn($definition);

        return $es;
    }
}
