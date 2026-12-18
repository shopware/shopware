<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\Exception as PdoException;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\ContentSystem\Layout\LayoutRowLock;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeLoader;

/**
 * Lock contention needs a second connection that sees the layout row, and only an outermost transaction retries,
 * so the layout is committed rather than wrapped in the test transaction {@see LayoutRowLockTest} uses.
 *
 * @internal
 */
#[Package('framework')]
class LayoutRowLockConcurrencyTest extends TestCase
{
    use KernelTestBehaviour;

    private string $layoutId;

    protected function setUp(): void
    {
        $this->layoutId = Uuid::randomHex();

        $this->repository()->create([[
            'id' => $this->layoutId,
            'name' => 'row-lock-' . $this->layoutId,
            'version' => '1.0.0',
            'rootSource' => 'category',
            'rootAssociations' => [],
            'layout' => [['id' => 'element', 'component' => TestElementTypeLoader::RESOLVABLE, 'properties' => []]],
        ]], Context::createDefaultContext());
    }

    protected function tearDown(): void
    {
        $this->repository()->delete([['id' => $this->layoutId]], Context::createDefaultContext());
    }

    #[TestDox('keeps another writer from locking the layout row while an operation runs under the lock, and lets it lock once the operation finished')]
    public function testAnotherWriterWaitsForTheLock(): void
    {
        $other = DriverManager::getConnection(static::getContainer()->get(Connection::class)->getParams());
        $other->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $blocked = $this->rowLock()->run($this->layoutId, fn (): bool => $this->tryLock($other));

            static::assertTrue($blocked);
            static::assertFalse($this->tryLock($other));
        } finally {
            $other->close();
        }
    }

    #[TestDox('retries the whole operation after a deadlock before any DAL write')]
    public function testDeadlockBeforeAWriteIsRetried(): void
    {
        $attempts = 0;

        $result = $this->rowLock()->run($this->layoutId, function () use (&$attempts): string {
            if (++$attempts === 1) {
                throw $this->deadlock();
            }

            return 'result';
        });

        static::assertSame('result', $result);
        static::assertSame(2, $attempts);
    }

    #[TestDox('does not retry a deadlock after a DAL write, so its callbacks never run twice, and writes nothing')]
    public function testDeadlockAfterAWriteIsNotRetried(): void
    {
        $attempts = 0;
        $deadlock = $this->deadlock();

        $this->expectExceptionObject($deadlock);

        try {
            $this->rowLock()->run($this->layoutId, function () use (&$attempts, $deadlock): void {
                ++$attempts;
                $this->repository()->update([['id' => $this->layoutId, 'name' => 'renamed']], Context::createDefaultContext());

                throw $deadlock;
            });
        } finally {
            static::assertSame(1, $attempts);
            $layout = $this->repository()->search(new Criteria([$this->layoutId]), Context::createDefaultContext())->getEntities()->first();
            static::assertInstanceOf(ContentLayoutEntity::class, $layout);
            static::assertSame('row-lock-' . $this->layoutId, $layout->getName());
        }
    }

    private function deadlock(): DeadlockException
    {
        return new DeadlockException(new PdoException('Deadlock found when trying to get lock', '40001', 1213), null);
    }

    /**
     * @return bool whether the lock wait timed out
     */
    private function tryLock(Connection $other): bool
    {
        $other->beginTransaction();

        try {
            $other->fetchOne(
                'SELECT 1 FROM `content_layout` WHERE `id` = :id FOR UPDATE',
                ['id' => Uuid::fromHexToBytes($this->layoutId)],
            );

            return false;
        } catch (LockWaitTimeoutException) {
            return true;
        } finally {
            $other->rollBack();
        }
    }

    private function rowLock(): LayoutRowLock
    {
        return static::getContainer()->get(LayoutRowLock::class);
    }

    /**
     * @return EntityRepository<ContentLayoutCollection>
     */
    private function repository(): EntityRepository
    {
        return static::getContainer()->get('content_layout.repository');
    }
}
