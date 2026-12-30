<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Framework;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\Update\Event\UpdatePostFinishEvent;
use Shopware\Core\Test\Stub\MessageBus\CollectingMessageBus;
use Shopware\Elasticsearch\Framework\Indexing\ElasticsearchIndexer;
use Shopware\Elasticsearch\Framework\Indexing\ElasticsearchIndexingMessage;
use Shopware\Elasticsearch\Framework\Indexing\IndexerOffset;
use Shopware\Elasticsearch\Framework\Indexing\IndexMappingUpdater;
use Shopware\Elasticsearch\Framework\SystemUpdateListener;

/**
 * @internal
 */
#[CoversClass(SystemUpdateListener::class)]
class SystemUpdateListenerTest extends TestCase
{
    public function testShouldDoNothingWhenNotSet(): void
    {
        $messageBus = new CollectingMessageBus();

        $mappingUpdater = $this->createMock(IndexMappingUpdater::class);
        $mappingUpdater
            ->expects($this->once())
            ->method('update');

        $listener = new SystemUpdateListener(
            $this->createMock(AbstractKeyValueStorage::class),
            $this->createMock(ElasticsearchIndexer::class),
            $messageBus,
            $mappingUpdater,
            new NullLogger(),
        );

        $listener($this->createMock(UpdatePostFinishEvent::class));

        static::assertCount(0, $messageBus->getMessages());
    }

    public function testShouldScheduleWithValues(): void
    {
        $messageBus = new CollectingMessageBus();

        $mappingUpdater = $this->createMock(IndexMappingUpdater::class);
        $mappingUpdater
            ->expects($this->once())
            ->method('update');

        $storage = $this->createMock(AbstractKeyValueStorage::class);
        $storage
            ->method('get')
            ->willReturn(['*']);

        $message = $this->createMock(ElasticsearchIndexingMessage::class);
        $message->method('getOffset')
            ->willReturn($this->createMock(IndexerOffset::class));

        $indexer = $this->createMock(ElasticsearchIndexer::class);
        $indexer
            ->method('iterate')
            ->willReturnCallback(function ($offset) use ($message) {
                return $offset === null
                    ? $message
                    : null;
            });

        $listener = new SystemUpdateListener(
            $storage,
            $indexer,
            $messageBus,
            $mappingUpdater,
            new NullLogger(),
        );

        $listener($this->createMock(UpdatePostFinishEvent::class));

        static::assertCount(1, $messageBus->getMessages());
    }

    public function testFailedMappingUpdateStillDispatchesReindex(): void
    {
        $messageBus = new CollectingMessageBus();

        $mappingUpdater = $this->createMock(IndexMappingUpdater::class);
        $mappingUpdater
            ->method('update')
            ->willThrowException(new \RuntimeException('mapping conflict'));

        $storage = $this->createMock(AbstractKeyValueStorage::class);
        $storage->method('get')->willReturn(['product']);
        $storage->expects($this->once())->method('remove')->with(SystemUpdateListener::CONFIG_KEY);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $listener = new SystemUpdateListener(
            $storage,
            $this->createIndexer(),
            $messageBus,
            $mappingUpdater,
            $logger,
        );

        $listener($this->createMock(UpdatePostFinishEvent::class));

        static::assertCount(1, $messageBus->getMessages());
    }

    public function testFailedReindexKeepsTheSchedule(): void
    {
        $storage = $this->createMock(AbstractKeyValueStorage::class);
        $storage->method('get')->willReturn(['product']);
        $storage->expects($this->never())->method('remove');

        $indexer = $this->createMock(ElasticsearchIndexer::class);
        $indexer
            ->method('iterate')
            ->willThrowException(new \RuntimeException('cluster unavailable'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $listener = new SystemUpdateListener(
            $storage,
            $indexer,
            new CollectingMessageBus(),
            $this->createMock(IndexMappingUpdater::class),
            $logger,
        );

        $listener($this->createMock(UpdatePostFinishEvent::class));
    }

    public function testErrorsAreNotSwallowed(): void
    {
        $mappingUpdater = $this->createMock(IndexMappingUpdater::class);
        $mappingUpdater
            ->method('update')
            ->willThrowException(new \TypeError('programming error'));

        $listener = new SystemUpdateListener(
            $this->createMock(AbstractKeyValueStorage::class),
            $this->createMock(ElasticsearchIndexer::class),
            new CollectingMessageBus(),
            $mappingUpdater,
            new NullLogger(),
        );

        $this->expectException(\TypeError::class);

        $listener($this->createMock(UpdatePostFinishEvent::class));
    }

    private function createIndexer(): ElasticsearchIndexer
    {
        $message = $this->createMock(ElasticsearchIndexingMessage::class);
        $message->method('getOffset')
            ->willReturn($this->createMock(IndexerOffset::class));

        $indexer = $this->createMock(ElasticsearchIndexer::class);
        $indexer
            ->method('iterate')
            ->willReturnCallback(static function ($offset) use ($message) {
                return $offset === null
                    ? $message
                    : null;
            });

        return $indexer;
    }
}
