<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Elasticsearch\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Adapter\Storage\MySQLKeyValueStorage;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Update\Event\UpdatePostFinishEvent;
use Shopware\Core\Test\Stub\MessageBus\CollectingMessageBus;
use Shopware\Elasticsearch\Framework\AbstractElasticsearchDefinition;
use Shopware\Elasticsearch\Framework\ElasticsearchRegistry;
use Shopware\Elasticsearch\Framework\Indexing\ElasticsearchIndexer;
use Shopware\Elasticsearch\Framework\Indexing\ElasticsearchIndexingMessage;
use Shopware\Elasticsearch\Framework\Indexing\IndexingDto;
use Shopware\Elasticsearch\Framework\Indexing\IndexMappingUpdater;
use Shopware\Elasticsearch\Framework\SystemUpdateListener;
use Shopware\Elasticsearch\Migration\V6_7\Migration1797584710ScheduleProductDisplayGroupKeyReindex;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Migration1797584710ScheduleProductDisplayGroupKeyReindex::class)]
class Migration1797584710ScheduleProductDisplayGroupKeyReindexTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use EnvTestBehaviour;
    use KernelTestBehaviour;

    private Connection $connection;

    private MySQLKeyValueStorage $storage;

    protected function setUp(): void
    {
        $this->connection = static::getContainer()->get(Connection::class);
        $this->storage = new MySQLKeyValueStorage($this->connection);
        $this->storage->remove(SystemUpdateListener::CONFIG_KEY);
    }

    public function testPostUpdateDispatchesProductBatchesEvenWhenStorageWasAlreadyLoaded(): void
    {
        static::assertFalse($this->storage->has(SystemUpdateListener::CONFIG_KEY));
        (new Migration1797584710ScheduleProductDisplayGroupKeyReindex())->update($this->connection);

        $definition = static::createStub(AbstractElasticsearchDefinition::class);
        $definition->method('getEntityDefinition')->willReturn(new ProductDefinition());
        $message = new ElasticsearchIndexingMessage(new IndexingDto(['id'], 'shop_product_1', 'product'), null, Context::createDefaultContext());
        $indexer = $this->createMock(ElasticsearchIndexer::class);
        $indexer->expects($this->once())->method('iterateMessages')->with(['product'])->willReturnCallback(static function () use ($message): \Generator {
            yield $message;
        });
        $bus = new CollectingMessageBus();
        $listener = new SystemUpdateListener(
            $this->storage,
            $indexer,
            $bus,
            static::createStub(IndexMappingUpdater::class),
            new NullLogger(),
            new ElasticsearchRegistry([$definition])
        );

        $listener(new UpdatePostFinishEvent(Context::createDefaultContext(), '6.7.17.0', '6.7.18.0'));

        static::assertCount(1, $bus->getMessages());
        static::assertSame($message, $bus->getMessages()[0]->getMessage());
        static::assertFalse($this->storage->has(SystemUpdateListener::CONFIG_KEY));
    }

    /**
     * @param list<string> $before
     * @param list<string> $after
     */
    #[DataProvider('schedules')]
    public function testMergesSchedulesIdempotently(array $before, array $after): void
    {
        $this->storage->set(SystemUpdateListener::CONFIG_KEY, $before);
        $migration = new Migration1797584710ScheduleProductDisplayGroupKeyReindex();
        $migration->update($this->connection);
        $migration->update($this->connection);

        static::assertSame($after, json_decode($this->storage->get(SystemUpdateListener::CONFIG_KEY), true, 512, \JSON_THROW_ON_ERROR));
    }

    /**
     * @return \Generator<string, array{list<string>, list<string>}>
     */
    public static function schedules(): \Generator
    {
        yield 'empty schedule' => [[], ['product']];
        yield 'another entity' => [['category'], ['category', 'product']];
        yield 'product already queued' => [['product', 'category'], ['product', 'category']];
        yield 'full rebuild' => [['*'], ['*']];
    }

    public function testFreshInstallationDoesNotScheduleARebuild(): void
    {
        $this->setEnvVars([MigrationStep::INSTALL_ENVIRONMENT_VARIABLE => true]);
        (new Migration1797584710ScheduleProductDisplayGroupKeyReindex())->update($this->connection);

        static::assertFalse($this->storage->has(SystemUpdateListener::CONFIG_KEY));
    }
}
