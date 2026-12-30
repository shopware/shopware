<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Adapter\Cache\InvalidatorStorage;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Statement;
use Doctrine\DBAL\TransactionIsolationLevel;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Adapter\Cache\InvalidatorStorage\MySQLInvalidatorStorage;
use Shopware\Core\Framework\Adapter\Database\MySQLFactory;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
class MySQLInvalidatorStorageTest extends TestCase
{
    use KernelTestBehaviour;

    private MySQLInvalidatorStorage $storage;

    private Connection $connection;

    private LoggerInterface&Stub $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = $this->getContainer()->get(Connection::class);
        // the exception test builds its own storage with a logger mock, every other test only needs a stub
        $this->logger = static::createStub(LoggerInterface::class);

        $this->storage = new MySQLInvalidatorStorage($this->connection, $this->logger);
    }

    protected function tearDown(): void
    {
        parent::setUp();

        $this->connection->executeStatement('DELETE FROM invalidation_tags');
    }

    public function testStoreSingleTag(): void
    {
        $this->storage->store(['tag1']);
        $result = $this->connection->fetchFirstColumn('SELECT tag FROM invalidation_tags');

        static::assertSame(['tag1'], $result);
    }

    public function testStoreMultipleTags(): void
    {
        $this->storage->store(['tag1', 'tag2', 'tag3']);
        $result = $this->connection->fetchFirstColumn('SELECT tag FROM invalidation_tags');

        static::assertSame(['tag1', 'tag2', 'tag3'], $result);
    }

    public function testStoreNoTags(): void
    {
        $this->storage->store([]);
        $result = $this->connection->fetchFirstColumn('SELECT tag FROM invalidation_tags');

        static::assertCount(0, $result);
    }

    public function testLoadAndDeleteSingleTag(): void
    {
        $this->storage->store(['tag1']);
        $result = $this->storage->loadAndDelete();

        static::assertSame(['tag1'], $result);
        $remaining = $this->connection->fetchFirstColumn('SELECT tag FROM invalidation_tags');
        static::assertCount(0, $remaining);
    }

    public function testLoadAndDeleteMultipleTags(): void
    {
        $this->storage->store(['tag1', 'tag2']);
        $result = $this->storage->loadAndDelete();

        static::assertSame(['tag1', 'tag2'], $result);
        $remaining = $this->connection->fetchFirstColumn('SELECT tag FROM invalidation_tags');
        static::assertCount(0, $remaining);
    }

    public function testLoadAndDeleteWhenEmpty(): void
    {
        $result = $this->storage->loadAndDelete();
        static::assertCount(0, $result);
    }

    public function testStoreDuplicateTags(): void
    {
        $this->storage->store(['tag1', 'tag1', 'tag2']);
        $result = $this->connection->fetchFirstColumn('SELECT tag FROM invalidation_tags');

        static::assertSame(['tag1', 'tag2'], $result);
    }

    public function testLoadAndDeleteOnlyDeletesSelectedItems(): void
    {
        $storage = new MySQLInvalidatorStorage(
            $this->connection,
            $this->logger,
            static fn (MySQLInvalidatorStorage $storage, array $tags) => $storage->store(['tag4', 'tag5', 'tag6']),
        );

        // store these first
        $this->storage->store(['tag1', 'tag2', 'tag3']);

        $tags = $storage->loadAndDelete();

        static::assertSame(['tag1', 'tag2', 'tag3'], $tags);

        $result = $this->connection->fetchFirstColumn('SELECT tag FROM invalidation_tags');

        static::assertSame(['tag4', 'tag5', 'tag6'], $result);
    }

    public function testLoadAndDeleteKeepsUnreadTagsWithinTheReadIdRange(): void
    {
        $storage = new MySQLInvalidatorStorage(
            $this->connection,
            $this->logger,
            fn (): int|string => $this->connection->insert('invalidation_tags', ['id' => Uuid::fromHexToBytes('0190000000007000800000000000000b'), 'tag' => 'tag2']),
        );

        $this->connection->insert('invalidation_tags', ['id' => Uuid::fromHexToBytes('0190000000007000800000000000000a'), 'tag' => 'tag1']);
        $this->connection->insert('invalidation_tags', ['id' => Uuid::fromHexToBytes('0190000000007000800000000000000c'), 'tag' => 'tag3']);

        $tags = $storage->loadAndDelete();

        static::assertSame(['tag1', 'tag3'], $tags);

        $result = $this->connection->fetchFirstColumn('SELECT tag FROM invalidation_tags');

        static::assertSame(['tag2'], $result);
    }

    public function testLoadAndDeleteDoesNotWaitForTagsLockedByAnotherTransaction(): void
    {
        // with only a few rows MySQL still uses the primary key, so use enough rows to make it consider a full table scan
        $expected = [];
        for ($i = 1; $i <= 20; ++$i) {
            $this->connection->insert('invalidation_tags', ['id' => Uuid::fromHexToBytes(\sprintf('01900000000070008000%012x', $i * 2)), 'tag' => 'tag' . $i]);
            $expected[] = 'tag' . $i;
        }

        // a parallel request stores a tag but did not commit yet
        $connection2 = MySQLFactory::create();
        $connection2->beginTransaction();
        $connection2->insert('invalidation_tags', ['id' => Uuid::fromHexToBytes(\sprintf('01900000000070008000%012x', 21)), 'tag' => 'locked']);

        $this->connection->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $tags = $this->storage->loadAndDelete();
        } finally {
            $this->connection->executeStatement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
            $connection2->commit();
        }

        static::assertSame($expected, $tags);

        $result = $this->connection->fetchFirstColumn('SELECT tag FROM invalidation_tags');

        static::assertSame(['locked'], $result);
    }

    public function testLoadAndDeleteWithParallelDelete(): void
    {
        // create a separate connection to simulate parallel request
        $connection2 = MySQLFactory::create();
        $storage2 = new MySQLInvalidatorStorage($connection2, $this->logger);

        $storage1 = new MySQLInvalidatorStorage(
            $this->connection,
            $this->logger,
            function () use ($storage2): void {
                // in the middle of the original request running `loadAndDelete`
                // 3. insert some more tags (in parallel worker)
                $storage2->store(['tag4', 'tag5', 'tag6']);
                $storage2->store(['tag7', 'tag8', 'tag9']);

                // 4. now load and delete (in parallel worker)
                // should only load and delete our tags inserted in this process
                // as other tags will be locked by parallel worker (first worker, step 2)
                $delete = $storage2->loadAndDelete();

                static::assertSame(['tag4', 'tag5', 'tag6', 'tag7', 'tag8', 'tag9'], $delete);
                $result = $this->connection->fetchFirstColumn('SELECT tag FROM invalidation_tags');
                static::assertSame(['tag1', 'tag2', 'tag3'], $result);
            },
        );

        // 1. store these first
        $storage1->store(['tag1', 'tag2', 'tag3']);

        // 2. load tags on original connection (which will trigger callable from above to simulate parallel request loading tags)
        $tags = $storage1->loadAndDelete();

        static::assertSame(['tag1', 'tag2', 'tag3'], $tags);

        $result = $this->connection->fetchFirstColumn('SELECT tag FROM invalidation_tags');

        static::assertSame([], $result);
    }

    public function testLoadAndDeleteExceptionIsCaughtAndLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')
            ->with('Cache tags could not be fetched or removed from storage. Possible deadlock encountered. If the error persists, try the redis adapter. Error: Deadlock');

        $connection = $this->createMock(Connection::class);

        $connection
            ->method('getTransactionIsolation')
            ->willReturn(TransactionIsolationLevel::READ_COMMITTED);

        $connection->expects($this->once())
            ->method('fetchAllAssociative')
            ->willReturn([['id' => 'id1', 'tag1'], ['id' => 'id2', 'tag2']]);

        $e = new class('Deadlock') extends \Exception implements RetryableException {};

        $statement = $this->createMock(Statement::class);
        $statement->expects($this->once())
            ->method('executeStatement')
            ->willThrowException($e);

        $connection->expects($this->once())
            ->method('prepare')
            ->with('DELETE FROM invalidation_tags WHERE id = :id')
            ->willReturn($statement);

        $connection->expects($this->once())
            ->method('transactional')
            ->willReturnCallback(static fn (callable $cb) => $cb());

        $storage = new MySQLInvalidatorStorage($connection, $logger);
        $storage->loadAndDelete();
    }
}
