<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\Exception as DriverException;
use Doctrine\DBAL\Exception\DeadlockException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\AtomicScope;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AtomicScope::class)]
class AtomicScopeTest extends TestCase
{
    private int $nestingLevel = 1;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = static::createStub(Connection::class);
        $this->connection->method('getTransactionNestingLevel')->willReturnCallback(fn (): int => $this->nestingLevel);
    }

    public function testOnlyTheTransactionOfTheScopeCanBeJoined(): void
    {
        static::assertFalse(AtomicScope::canJoin($this->connection));

        $result = AtomicScope::open($this->connection, function (): string {
            static::assertTrue(AtomicScope::canJoin($this->connection));

            $this->nestingLevel = 2;
            static::assertFalse(AtomicScope::canJoin($this->connection));
            $this->nestingLevel = 1;

            AtomicScope::suspend($this->connection, fn () => static::assertFalse(AtomicScope::canJoin($this->connection)));
            static::assertTrue(AtomicScope::canJoin($this->connection));

            return AtomicScope::join($this->connection, static fn (): string => 'result');
        });

        static::assertSame('result', $result);
        static::assertFalse(AtomicScope::canJoin($this->connection));
    }

    public function testSuspendWithoutScopeExecutesTheClosure(): void
    {
        static::assertSame('result', AtomicScope::suspend($this->connection, static fn (): string => 'result'));
    }

    public function testCaughtFailureOfAJoinedPartFailsTheScope(): void
    {
        $failure = new \RuntimeException('failed');

        $this->expectExceptionObject(DataAbstractionLayerException::atomicTransactionFailed($failure));

        AtomicScope::open($this->connection, function () use ($failure): void {
            $this->swallow(fn () => AtomicScope::join($this->connection, static fn (): never => throw $failure));
        });
    }

    public function testCaughtFailureOfASuspendedPartDoesNotFailTheScope(): void
    {
        $result = AtomicScope::open($this->connection, function (): string {
            $this->swallow(fn () => AtomicScope::suspend($this->connection, static fn (): never => throw new \RuntimeException('failed')));

            return 'result';
        });

        static::assertSame('result', $result);
    }

    public function testLostTransactionCanNotBeJoinedAndFailsAllScopes(): void
    {
        $deadlock = new DeadlockException(new DriverException('Deadlock found'), null);

        try {
            AtomicScope::open($this->connection, function () use ($deadlock): void {
                $this->swallow(fn () => AtomicScope::suspend($this->connection, static fn (): never => throw $deadlock));

                $refused = $this->swallow(fn (): bool => AtomicScope::canJoin($this->connection));
                static::assertSame($deadlock, $refused->getPrevious());
            });
            static::fail('The scope must fail');
        } catch (DataAbstractionLayerException $e) {
            static::assertSame(DataAbstractionLayerException::ATOMIC_TRANSACTION_FAILED, $e->getErrorCode());
            static::assertSame($deadlock, $e->getPrevious());
        }

        static::assertFalse(AtomicScope::canJoin($this->connection));
    }

    private function swallow(\Closure $closure): \Throwable
    {
        try {
            $closure();
        } catch (\Throwable $e) {
            return $e;
        }

        static::fail('Expected an exception');
    }
}
