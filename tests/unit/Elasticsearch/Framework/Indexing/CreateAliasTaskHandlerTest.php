<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Framework\Indexing;

use Doctrine\DBAL\Connection;
use OpenSearch\Client;
use OpenSearch\Namespaces\IndicesNamespace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Shopware\Elasticsearch\Framework\Indexing\CreateAliasTaskHandler;
use Shopware\Elasticsearch\Framework\Indexing\Event\ElasticsearchIndexAliasSwitchedEvent;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(CreateAliasTaskHandler::class)]
class CreateAliasTaskHandlerTest extends TestCase
{
    public function testHandleLogsErrors(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('fetchAllAssociative')
            ->willThrowException(new \Exception('test'));

        $elasticsearchHelper = $this->createMock(ElasticsearchHelper::class);
        $elasticsearchHelper
            ->expects($this->once())
            ->method('logAndThrowException');

        $handler = new CreateAliasTaskHandler(
            static::createStub(EntityRepository::class),
            static::createStub(LoggerInterface::class),
            static::createStub(Client::class),
            $connection,
            $elasticsearchHelper,
            [],
            new EventDispatcher(),
        );

        $handler->run();
    }

    public function testHandleEmptyTable(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('fetchAllAssociative')
            ->willReturn([]);

        $client = $this->createMock(Client::class);
        $client->expects($this->never())->method('indices');

        $handler = new CreateAliasTaskHandler(
            static::createStub(EntityRepository::class),
            static::createStub(LoggerInterface::class),
            $client,
            $connection,
            static::createStub(ElasticsearchHelper::class),
            [],
            new EventDispatcher(),
        );

        $handler->run();
    }

    public function testHandleRun(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('fetchAllAssociative')
            ->willReturn([
                [
                    'id' => 1,
                    'index' => 'index',
                    'alias' => 'alias',
                    'doc_count' => 1,
                ],
                [
                    'id' => 2,
                    'index' => 'second',
                    'alias' => 'second_alias',
                    'doc_count' => 0,
                ],
            ]);

        $connection
            ->expects($this->once())
            ->method('executeStatement');

        $client = static::createStub(Client::class);
        $indices = $this->createMock(IndicesNamespace::class);
        $indices->method('exists')->willReturn(true);

        $indices
            ->expects($this->once())
            ->method('putSettings')
            ->with([
                'index' => 'second',
                'body' => [
                    'number_of_replicas' => 1,
                    'refresh_interval' => null,
                ],
            ]);

        $indices
            ->expects($this->once())
            ->method('putAlias')
            ->with(['index' => 'second', 'name' => 'second_alias']);

        $client
            ->method('indices')
            ->willReturn($indices);

        $eventDispatcher = new EventDispatcher();

        $called = false;

        $eventDispatcher->addListener(ElasticsearchIndexAliasSwitchedEvent::class, static function (ElasticsearchIndexAliasSwitchedEvent $event) use (&$called): void {
            $changes = $event->getChanges();
            static::assertArrayHasKey('second', $changes);

            static::assertSame('second_alias', $changes['second']);

            $called = true;
        });

        $handler = new CreateAliasTaskHandler(
            static::createStub(EntityRepository::class),
            static::createStub(LoggerInterface::class),
            $client,
            $connection,
            static::createStub(ElasticsearchHelper::class),
            ['settings' => ['index' => ['number_of_replicas' => 1]]],
            $eventDispatcher,
        );

        $handler->run();

        static::assertTrue($called, 'Event has not been fired');
    }

    public function testHandleRunSwapsAliasBecauseExists(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('fetchAllAssociative')
            ->willReturn([
                [
                    'id' => 2,
                    'index' => 'index',
                    'alias' => 'alias',
                    'doc_count' => 0,
                ],
            ]);

        $connection
            ->expects($this->once())
            ->method('executeStatement');

        $client = static::createStub(Client::class);
        $indices = static::createStub(IndicesNamespace::class);
        $indices->method('exists')->willReturn(true);

        $indices
            ->method('existsAlias')
            ->willReturn(true);

        $indices
            ->method('getAlias')
            ->willReturn([
                'old_index' => [
                    'alias',
                ],
            ]);

        $indices
            ->method('updateAliases');

        $client
            ->method('indices')
            ->willReturn($indices);

        $handler = new CreateAliasTaskHandler(
            static::createStub(EntityRepository::class),
            static::createStub(LoggerInterface::class),
            $client,
            $connection,
            static::createStub(ElasticsearchHelper::class),
            ['settings' => ['index' => ['number_of_replicas' => 1]]],
            new EventDispatcher(),
        );

        $handler->run();
    }

    public function testHandleRunKeepsAliasOnIndexThatAlreadyHoldsIt(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->method('fetchAllAssociative')
            ->willReturn([
                [
                    'id' => 2,
                    'entity' => 'product',
                    'index' => 'index',
                    'alias' => 'alias',
                    'doc_count' => 0,
                ],
            ]);

        $connection
            ->expects($this->once())
            ->method('executeStatement')
            ->with('DELETE FROM elasticsearch_index_task WHERE id = :id', ['id' => 2]);

        $indices = $this->createMock(IndicesNamespace::class);
        $indices->method('exists')->willReturn(true);
        $indices->method('existsAlias')->willReturn(true);
        $indices->method('getAlias')->willReturn(['index' => ['aliases' => ['alias' => []]]]);
        $indices->expects($this->never())->method('putAlias');
        $indices
            ->expects($this->once())
            ->method('updateAliases')
            ->with(['body' => ['actions' => [['add' => ['index' => 'index', 'alias' => 'alias']]]]]);

        $client = static::createStub(Client::class);
        $client->method('indices')->willReturn($indices);

        $handler = new CreateAliasTaskHandler(
            static::createStub(EntityRepository::class),
            static::createStub(LoggerInterface::class),
            $client,
            $connection,
            static::createStub(ElasticsearchHelper::class),
            ['settings' => ['index' => ['number_of_replicas' => 1]]],
            new EventDispatcher(),
        );

        $handler->run();
    }

    public function testHandleRunKeepsReplicasWhenNotConfigured(): void
    {
        $connection = static::createStub(Connection::class);
        $connection
            ->method('fetchAllAssociative')
            ->willReturn([
                [
                    'id' => 2,
                    'entity' => 'product',
                    'index' => 'index',
                    'alias' => 'alias',
                    'doc_count' => 0,
                ],
            ]);

        $indices = $this->createMock(IndicesNamespace::class);
        $indices->method('exists')->willReturn(true);
        $indices
            ->expects($this->once())
            ->method('putSettings')
            ->with([
                'index' => 'index',
                'body' => ['refresh_interval' => null],
            ]);

        $client = static::createStub(Client::class);
        $client->method('indices')->willReturn($indices);

        $handler = new CreateAliasTaskHandler(
            static::createStub(EntityRepository::class),
            static::createStub(LoggerInterface::class),
            $client,
            $connection,
            static::createStub(ElasticsearchHelper::class),
            ['settings' => ['index' => ['number_of_replicas' => null]]],
            new EventDispatcher(),
        );

        $handler->run();
    }

    public function testHandleRunDropsTaskOfDeletedIndex(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->method('fetchAllAssociative')
            ->willReturn([
                [
                    'id' => 2,
                    'entity' => 'product',
                    'index' => 'deleted_index',
                    'alias' => 'alias',
                    'doc_count' => 0,
                ],
            ]);

        $connection
            ->expects($this->once())
            ->method('executeStatement');

        $indices = $this->createMock(IndicesNamespace::class);
        $indices->method('exists')->willReturn(false);
        $indices->expects($this->never())->method('refresh');
        $indices->expects($this->never())->method('putAlias');
        $indices->expects($this->never())->method('updateAliases');

        $client = static::createStub(Client::class);
        $client->method('indices')->willReturn($indices);

        $logger = $this->createMock(LoggerInterface::class);
        $logger
            ->expects($this->once())
            ->method('warning')
            ->with('Dropped the alias switch of the Elasticsearch index "deleted_index", because the index no longer exists. Reindex the entity "product" to rebuild it.');

        $handler = new CreateAliasTaskHandler(
            static::createStub(EntityRepository::class),
            $logger,
            $client,
            $connection,
            static::createStub(ElasticsearchHelper::class),
            ['settings' => ['index' => ['number_of_replicas' => 1]]],
            new EventDispatcher(),
        );

        $handler->run();
    }
}
