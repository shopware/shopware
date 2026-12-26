<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Lock;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Lock\LockManager;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(LockManager::class)]
class LockManagerTest extends TestCase
{
    public function testRunIfFreeRunsCallbackAndReleasesLock(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->expects($this->once())->method('acquire')->with(false)->willReturn(true);
        $lock->expects($this->once())->method('release');

        $manager = new LockManager($this->createLockFactory('test-lock', LockManager::DEFAULT_TTL, $lock));

        $result = $manager->runIfFree('test-lock', static fn (): string => 'result', static fn (): string => 'fallback');

        static::assertSame('result', $result);
    }

    public function testRunIfFreeReleasesLockWhenCallbackThrows(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $lock->expects($this->once())->method('release');

        $manager = new LockManager($this->createLockFactory('test-lock', LockManager::DEFAULT_TTL, $lock));

        $this->expectExceptionObject(new \RuntimeException('callback failed'));

        $manager->runIfFree(
            'test-lock',
            static function (): void {
                throw new \RuntimeException('callback failed');
            },
            static function (): void {
            },
        );
    }

    public function testRunIfFreeRunsFallbackWhenLockIsHeld(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->expects($this->once())->method('acquire')->with(false)->willReturn(false);
        $lock->expects($this->never())->method('release');

        $manager = new LockManager($this->createLockFactory('test-lock', 5.0, $lock));

        $result = $manager->runIfFree(
            'test-lock',
            static fn (): string => 'locked',
            static fn (): string => 'fallback',
            ttl: 5.0,
        );

        static::assertSame('fallback', $result);
    }

    public function testWaitAndRunAcquiresBlockingAndReleasesLock(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->expects($this->once())->method('acquire')->with(true)->willReturn(true);
        $lock->expects($this->once())->method('release');

        $manager = new LockManager($this->createLockFactory('test-lock', 10.0, $lock));

        $result = $manager->waitAndRun('test-lock', static fn (): string => 'result', ttl: 10.0);

        static::assertSame('result', $result);
    }

    public function testWaitAndRunReleasesLockWhenCallbackThrows(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $lock->expects($this->once())->method('release');

        $manager = new LockManager($this->createLockFactory('test-lock', LockManager::DEFAULT_TTL, $lock));

        $this->expectExceptionObject(new \RuntimeException('callback failed'));

        $manager->waitAndRun('test-lock', static function (): void {
            throw new \RuntimeException('callback failed');
        });
    }

    public function testAcquireIfFreeReturnsLockWithoutReleasingIt(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->expects($this->once())->method('acquire')->with(false)->willReturn(true);
        $lock->expects($this->never())->method('release');

        $manager = new LockManager($this->createLockFactory('test-lock', 10.0, $lock));

        static::assertSame($lock, $manager->acquireIfFree('test-lock', ttl: 10.0));
    }

    public function testAcquireIfFreeReturnsNullWhenLockIsHeld(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->expects($this->once())->method('acquire')->with(false)->willReturn(false);
        $lock->expects($this->never())->method('release');

        $manager = new LockManager($this->createLockFactory('test-lock', LockManager::DEFAULT_TTL, $lock));

        static::assertNull($manager->acquireIfFree('test-lock'));
    }

    public function testWaitAndAcquireReturnsLockAfterBlockingAcquisition(): void
    {
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->expects($this->once())->method('acquire')->with(true)->willReturn(true);
        $lock->expects($this->never())->method('release');

        $manager = new LockManager($this->createLockFactory('test-lock', LockManager::DEFAULT_TTL, $lock));

        static::assertSame($lock, $manager->waitAndAcquire('test-lock'));
    }

    public function testAcquireIfFreePropagatesLockAcquiringException(): void
    {
        $exception = new LockAcquiringException();

        $lock = static::createStub(SharedLockInterface::class);
        $lock->method('acquire')->willThrowException($exception);

        $manager = new LockManager($this->createLockFactory('test-lock', LockManager::DEFAULT_TTL, $lock));

        $this->expectExceptionObject($exception);

        $manager->acquireIfFree('test-lock');
    }

    public function testWaitAndAcquirePropagatesLockConflictedException(): void
    {
        $exception = new LockConflictedException();

        $lock = static::createStub(SharedLockInterface::class);
        $lock->method('acquire')->willThrowException($exception);

        $manager = new LockManager($this->createLockFactory('test-lock', LockManager::DEFAULT_TTL, $lock));

        $this->expectExceptionObject($exception);

        $manager->waitAndAcquire('test-lock');
    }

    public function testHeldLockIsVisibleAcrossMethodsOfTheSameStore(): void
    {
        $manager = new LockManager(new LockFactory(new InMemoryStore()));

        $lock = $manager->acquireIfFree('shared-key');
        static::assertNotNull($lock);

        static::assertNull($manager->acquireIfFree('shared-key'));
        static::assertSame('fallback', $manager->runIfFree('shared-key', static fn (): string => 'callback', static fn (): string => 'fallback'));

        $lock->release();

        static::assertSame('callback', $manager->runIfFree('shared-key', static fn (): string => 'callback', static fn (): string => 'fallback'));
        static::assertSame('callback', $manager->waitAndRun('shared-key', static fn (): string => 'callback'));
        static::assertNotNull($manager->acquireIfFree('shared-key'));
    }

    private function createLockFactory(string $expectedKey, float $expectedTtl, SharedLockInterface $lock): LockFactory
    {
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->expects($this->once())
            ->method('createLock')
            ->with($expectedKey, $expectedTtl)
            ->willReturn($lock);

        return $lockFactory;
    }
}
