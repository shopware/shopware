<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Revision;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredTreeCodec;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionStore;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeLoader;
use Symfony\Component\Process\PhpProcess;

/**
 * Two writers need two connections that see each other's commits, so the layouts are committed rather than wrapped
 * in a test transaction, and {@see LayoutRevisionService} runs as the outermost transaction, as it does in production.
 *
 * @internal
 */
#[Package('framework')]
class LayoutRevisionConcurrencyTest extends TestCase
{
    use KernelTestBehaviour;

    /**
     * Adjacent in the unique live index, so no other layout's live entry lies between them.
     */
    private const FIRST_LAYOUT_ID = 'fffffffffffffffffffffffffffffffe';

    private const SECOND_LAYOUT_ID = 'ffffffffffffffffffffffffffffffff';

    private Connection $connection;

    private Context $context;

    /**
     * @var list<string>
     */
    private array $layoutIds = [];

    protected function setUp(): void
    {
        $this->connection = static::getContainer()->get(Connection::class);
        $this->context = Context::createDefaultContext();

        // The fixed ids are committed outside a test transaction, so a run aborted before tearDown() leaves them behind.
        $this->connection->executeStatement(
            'DELETE FROM `content_layout` WHERE `id` IN (:ids)',
            ['ids' => Uuid::fromHexToBytesList([self::FIRST_LAYOUT_ID, self::SECOND_LAYOUT_ID])],
            ['ids' => ArrayParameterType::BINARY],
        );
    }

    protected function tearDown(): void
    {
        if ($this->layoutIds !== []) {
            $this->repository()->delete(array_map(static fn (string $id): array => ['id' => $id], $this->layoutIds), $this->context);
        }
    }

    #[TestDox('adopts the columns of two adjacent layouts without one first adoption waiting on the other')]
    public function testFirstAdoptionsOfAdjacentLayoutsDoNotWaitOnEachOther(): void
    {
        $this->createLayout(self::FIRST_LAYOUT_ID);
        $this->createLayout(self::SECOND_LAYOUT_ID);

        $other = DriverManager::getConnection($this->connection->getParams());
        $lockWaitTimeout = $this->connection->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout');
        $this->connection->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $other->beginTransaction();
            $other->fetchOne('SELECT 1 FROM `content_layout` WHERE `id` = :id FOR UPDATE', ['id' => Uuid::fromHexToBytes(self::SECOND_LAYOUT_ID)]);
            $store = new LayoutRevisionStore($other, static::getContainer()->get(StoredTreeCodec::class));
            $revisionId = Uuid::randomHex();
            $store->adoptLayoutColumn(self::SECOND_LAYOUT_ID, $revisionId, null, new \DateTimeImmutable(), null);
            $store->moveLivePointer(self::SECOND_LAYOUT_ID, $revisionId, null);

            $draft = $this->service()->createDraft(self::FIRST_LAYOUT_ID, $this->context);

            static::assertSame($draft->liveAtOpen, static::getContainer()->get(LayoutRevisionStore::class)->publication(self::FIRST_LAYOUT_ID)['revisionId'] ?? null);
        } finally {
            try {
                $other->rollBack();
                $other->close();
            } finally {
                $this->connection->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . (int) $lockWaitTimeout);
            }
        }
    }

    #[TestDox('rejects a publish that waited on the layout lock, since it sees the layout write committed meanwhile')]
    public function testAPublishThatWaitedSeesTheCommittedWrite(): void
    {
        $layoutId = Uuid::randomHex();
        $this->createLayout($layoutId);
        $draft = $this->service()->createDraft($layoutId, $this->context);

        $writer = $this->writeInAnotherProcess($layoutId, [new StoredElement('meanwhile', TestElementTypeLoader::RESOLVABLE)], (int) $this->connection->fetchOne('SELECT CONNECTION_ID()'));
        $writer->start();
        static::assertTrue(
            $writer->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'locked')),
            'The writer process ended before it took the lock: ' . $writer->getErrorOutput(),
        );

        try {
            $this->service()->publish($layoutId, $draft->id, $draft->head, $this->context);
            static::fail('The publish must conflict with the write it waited for.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::LAYOUT_PUBLISH_CONFLICT, $exception->getErrorCode());
        } finally {
            $writer->wait();
        }

        static::assertTrue($writer->isSuccessful(), $writer->getErrorOutput());
        static::assertSame("locked\nwaited\n", $writer->getOutput());
        static::assertStringContainsString('meanwhile', (string) $this->connection->fetchOne(
            'SELECT `layout` FROM `content_layout` WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes($layoutId)],
        ));
    }

    #[TestDox('rejects a live edit that waited on the layout lock before deriving, since it sees the layout write committed meanwhile')]
    public function testALiveEditThatWaitedSeesTheCommittedWrite(): void
    {
        $layoutId = Uuid::randomHex();
        $this->createLayout($layoutId);
        $liveBefore = $this->service()->createDraft($layoutId, $this->context)->liveAtOpen;
        $derived = false;

        $writer = $this->writeInAnotherProcess($layoutId, [new StoredElement('meanwhile', TestElementTypeLoader::RESOLVABLE)], (int) $this->connection->fetchOne('SELECT CONNECTION_ID()'));
        $writer->start();
        static::assertTrue(
            $writer->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'locked')),
            'The writer process ended before it took the lock: ' . $writer->getErrorOutput(),
        );

        try {
            $this->service()->edit($layoutId, $liveBefore, static function (array $tree) use (&$derived): StoredTree {
                $derived = true;

                return new StoredTree($tree, null, []);
            }, false, $this->context);
            static::fail('The live edit must conflict with the write it waited for.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::LAYOUT_VERSION_CONFLICT, $exception->getErrorCode());
        } finally {
            $writer->wait();
        }

        static::assertFalse($derived);
        static::assertTrue($writer->isSuccessful(), $writer->getErrorOutput());
        static::assertSame("locked\nwaited\n", $writer->getOutput());
        static::assertStringContainsString('meanwhile', (string) $this->connection->fetchOne(
            'SELECT `layout` FROM `content_layout` WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes($layoutId)],
        ));
    }

    /**
     * Locks the layout row, writes the column and holds the lock until the session `$waiterConnectionId` waits for a
     * lock, then commits.
     *
     * @param list<StoredElement> $tree
     */
    private function writeInAnotherProcess(string $layoutId, array $tree, int $waiterConnectionId): PhpProcess
    {
        $params = $this->connection->getParams();
        $dsn = \sprintf('mysql:host=%s;port=%d;dbname=%s', $params['host'] ?? '127.0.0.1', $params['port'] ?? 3306, $params['dbname'] ?? '');
        $layout = static::getContainer()->get(StoredTreeCodec::class)->encodeToJson($tree);

        return new PhpProcess(\sprintf(
            <<<'PHP'
                <?php
                $pdo = new PDO(%s, %s, %s, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $pdo->beginTransaction();
                $pdo->prepare('SELECT 1 FROM `content_layout` WHERE `id` = UNHEX(?) FOR UPDATE')->execute([%s]);
                $pdo->prepare('UPDATE `content_layout` SET `layout` = ?, `updated_at` = NOW(3) WHERE `id` = UNHEX(?)')->execute([%s, %s]);
                echo "locked\n";
                $waited = false;
                for ($i = 0; $i < 200 && !$waited; ++$i) {
                    usleep(50000);
                    $waited = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state = 'LOCK WAIT' AND trx_mysql_thread_id = %d")->fetchColumn() > 0;
                }
                $pdo->commit();
                echo $waited ? "waited\n" : "never waited\n";
                PHP,
            var_export($dsn, true),
            var_export($params['user'] ?? 'root', true),
            var_export($params['password'] ?? '', true),
            var_export($layoutId, true),
            var_export($layout, true),
            var_export($layoutId, true),
            $waiterConnectionId,
        ));
    }

    private function createLayout(string $id): void
    {
        $this->layoutIds[] = $id;
        $this->repository()->create([[
            'id' => $id,
            'name' => 'revision-concurrency-' . $id,
            'version' => '1.0.0',
            'rootSource' => 'category',
            'rootAssociations' => [],
            'layout' => [['id' => 'element', 'component' => TestElementTypeLoader::RESOLVABLE, 'properties' => []]],
        ]], $this->context);
    }

    private function service(): LayoutRevisionService
    {
        return static::getContainer()->get(LayoutRevisionService::class);
    }

    /**
     * @return EntityRepository<ContentLayoutCollection>
     */
    private function repository(): EntityRepository
    {
        return static::getContainer()->get('content_layout.repository');
    }
}
