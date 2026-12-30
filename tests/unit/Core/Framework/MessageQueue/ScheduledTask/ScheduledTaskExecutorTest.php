<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\DynamicallyScheduledTaskHandler;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskDefinition;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskEntity;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskExecutor;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Clock\MockClock;

/**
 * @internal
 */
#[CoversClass(ScheduledTaskExecutor::class)]
class ScheduledTaskExecutorTest extends TestCase
{
    public function testRunsWithoutScheduleWhenTaskHasNoId(): void
    {
        $repository = new StaticEntityRepository([]);

        $handler = $this->createHandler($repository);
        $executor = new ScheduledTaskExecutor($repository, static::createStub(LoggerInterface::class), new MockClock());

        $executor->execute($handler, new TestExecutorTask());

        static::assertTrue($handler->wasCalled);
        static::assertSame([], $repository->updates);
    }

    public function testReturnsEarlyWhenTaskNotFound(): void
    {
        $repository = new StaticEntityRepository([new ScheduledTaskCollection()]);

        $handler = $this->createHandler($repository);
        $executor = new ScheduledTaskExecutor($repository, static::createStub(LoggerInterface::class), new MockClock());

        $executor->execute($handler, $this->createTask());

        static::assertFalse($handler->wasCalled);
        static::assertSame([], $repository->updates);
    }

    public function testReturnsEarlyWhenExecutionIsNotAllowed(): void
    {
        $task = $this->createTask();
        $entity = $this->createEntity($task->getTaskId(), ScheduledTaskDefinition::STATUS_SCHEDULED);

        $repository = new StaticEntityRepository([new ScheduledTaskCollection([$entity])]);

        $handler = $this->createHandler($repository);
        $executor = new ScheduledTaskExecutor($repository, static::createStub(LoggerInterface::class), new MockClock());

        $executor->execute($handler, $task);

        static::assertFalse($handler->wasCalled);
        static::assertSame([], $repository->updates);
    }

    public function testHappyPathMarksRunningAndReschedules(): void
    {
        $task = $this->createTask();
        $now = new \DateTimeImmutable('2026-06-08 12:00:00');
        $entity = $this->createEntity(
            $task->getTaskId(),
            ScheduledTaskDefinition::STATUS_QUEUED,
            new \DateTimeImmutable('2026-06-08 11:59:00'),
            300,
        );

        $repository = new StaticEntityRepository([new ScheduledTaskCollection([$entity])]);

        $handler = $this->createHandler($repository);
        $executor = new ScheduledTaskExecutor($repository, static::createStub(LoggerInterface::class), new MockClock($now));

        $executor->execute($handler, $task);

        static::assertTrue($handler->wasCalled);

        $payloads = $repository->getPayloads(StaticEntityRepository::UPDATE);
        static::assertCount(2, $payloads);

        // first the task is marked running
        static::assertSame(ScheduledTaskDefinition::STATUS_RUNNING, $payloads[0]['status']);
        static::assertSame($task->getTaskId(), $payloads[0]['id']);

        // then it gets rescheduled
        static::assertSame(ScheduledTaskDefinition::STATUS_SCHEDULED, $payloads[1]['status']);
        static::assertEquals($now, $payloads[1]['lastExecutionTime']);
        static::assertEquals(new \DateTimeImmutable('2026-06-08 12:04:00'), $payloads[1]['nextExecutionTime']);
    }

    public function testRescheduleUsesNowWhenNextExecutionIsInThePast(): void
    {
        $task = $this->createTask();
        $now = new \DateTimeImmutable('2026-06-08 12:00:00');
        $entity = $this->createEntity(
            $task->getTaskId(),
            ScheduledTaskDefinition::STATUS_QUEUED,
            new \DateTimeImmutable('2026-06-07 12:00:00'),
            60,
        );

        $repository = new StaticEntityRepository([new ScheduledTaskCollection([$entity])]);

        $handler = $this->createHandler($repository);
        $executor = new ScheduledTaskExecutor($repository, static::createStub(LoggerInterface::class), new MockClock($now));

        $executor->execute($handler, $task);

        $payloads = $repository->getPayloads(StaticEntityRepository::UPDATE);
        static::assertEquals($now, $payloads[1]['nextExecutionTime']);
    }

    public function testFailureWithoutRescheduleMarksFailedAndRethrows(): void
    {
        $task = $this->createTask();
        $entity = $this->createEntity($task->getTaskId(), ScheduledTaskDefinition::STATUS_QUEUED);

        $repository = new StaticEntityRepository([new ScheduledTaskCollection([$entity])]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        $handler = $this->createHandler($repository, throw: new \RuntimeException('boom'));
        $executor = new ScheduledTaskExecutor($repository, $logger, new MockClock());

        try {
            $executor->execute($handler, $task);
            static::fail('Expected exception was not thrown');
        } catch (\RuntimeException $e) {
            static::assertSame('boom', $e->getMessage());
        }

        $payloads = $repository->getPayloads(StaticEntityRepository::UPDATE);
        static::assertCount(2, $payloads);
        static::assertSame(ScheduledTaskDefinition::STATUS_RUNNING, $payloads[0]['status']);
        static::assertSame(ScheduledTaskDefinition::STATUS_FAILED, $payloads[1]['status']);
    }

    public function testFailureWithRescheduleOnFailureLogsAndReschedules(): void
    {
        $task = new TestRescheduleExecutorTask();
        $task->setTaskId(Uuid::randomHex());
        $entity = $this->createEntity($task->getTaskId(), ScheduledTaskDefinition::STATUS_QUEUED);

        $repository = new StaticEntityRepository([new ScheduledTaskCollection([$entity])]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $handler = $this->createHandler($repository, throw: new \RuntimeException('boom'));
        $executor = new ScheduledTaskExecutor($repository, $logger, new MockClock());

        $executor->execute($handler, $task);

        $payloads = $repository->getPayloads(StaticEntityRepository::UPDATE);
        static::assertCount(2, $payloads);
        static::assertSame(ScheduledTaskDefinition::STATUS_RUNNING, $payloads[0]['status']);
        static::assertSame(ScheduledTaskDefinition::STATUS_SCHEDULED, $payloads[1]['status']);
    }

    public function testDynamicHandlerNextExecutionTimeIsPersisted(): void
    {
        $task = $this->createTask();
        $now = new \DateTimeImmutable('2026-06-08 12:00:00');
        $next = new \DateTimeImmutable('2026-06-09 08:00:00');
        $entity = $this->createEntity($task->getTaskId(), ScheduledTaskDefinition::STATUS_QUEUED);

        $repository = new StaticEntityRepository([new ScheduledTaskCollection([$entity])]);

        $handler = new TestDynamicExecutorHandler($repository, static::createStub(LoggerInterface::class), $next);
        $executor = new ScheduledTaskExecutor($repository, static::createStub(LoggerInterface::class), new MockClock($now));

        $executor->execute($handler, $task);

        $payloads = $repository->getPayloads(StaticEntityRepository::UPDATE);
        static::assertCount(2, $payloads);
        static::assertSame(ScheduledTaskDefinition::STATUS_SCHEDULED, $payloads[1]['status']);
        static::assertEquals($next, $payloads[1]['nextExecutionTime']);
    }

    public function testDynamicHandlerFallsBackToDefaultScheduleWhenNull(): void
    {
        $task = $this->createTask();
        $now = new \DateTimeImmutable('2026-06-08 12:00:00');
        $entity = $this->createEntity(
            $task->getTaskId(),
            ScheduledTaskDefinition::STATUS_QUEUED,
            new \DateTimeImmutable('2026-06-08 11:59:00'),
            300,
        );

        $repository = new StaticEntityRepository([new ScheduledTaskCollection([$entity])]);

        $handler = new TestDynamicExecutorHandler($repository, static::createStub(LoggerInterface::class), null);
        $executor = new ScheduledTaskExecutor($repository, static::createStub(LoggerInterface::class), new MockClock($now));

        $executor->execute($handler, $task);

        $payloads = $repository->getPayloads(StaticEntityRepository::UPDATE);
        static::assertEquals(new \DateTimeImmutable('2026-06-08 12:04:00'), $payloads[1]['nextExecutionTime']);
    }

    public function testDynamicHandlerNextExecutionTimeIsClampedToNow(): void
    {
        $task = $this->createTask();
        $now = new \DateTimeImmutable('2026-06-08 12:00:00');
        $entity = $this->createEntity($task->getTaskId(), ScheduledTaskDefinition::STATUS_QUEUED);

        $repository = new StaticEntityRepository([new ScheduledTaskCollection([$entity])]);

        // the handler returns a time in the past, which must be clamped to now
        $handler = new TestDynamicExecutorHandler($repository, static::createStub(LoggerInterface::class), new \DateTimeImmutable('2026-06-07 00:00:00'));
        $executor = new ScheduledTaskExecutor($repository, static::createStub(LoggerInterface::class), new MockClock($now));

        $executor->execute($handler, $task);

        $payloads = $repository->getPayloads(StaticEntityRepository::UPDATE);
        static::assertEquals($now, $payloads[1]['nextExecutionTime']);
    }

    public function testLegacyRescheduleOverrideIsHonoredBeforeMajor(): void
    {
        Feature::fake([], function (): void {
            $task = $this->createTask();
            $entity = $this->createEntity($task->getTaskId(), ScheduledTaskDefinition::STATUS_QUEUED);

            $repository = new StaticEntityRepository([new ScheduledTaskCollection([$entity])]);

            $legacyHandler = new TestLegacyRescheduleHandler($repository, $this->createStub(LoggerInterface::class));
            $legacyHandler->setClock(new MockClock());
            $executor = new ScheduledTaskExecutor($repository, $this->createStub(LoggerInterface::class), new MockClock());

            $executor->execute($legacyHandler, $task);

            $payloads = $repository->getPayloads(StaticEntityRepository::UPDATE);
            static::assertCount(2, $payloads);
            // the legacy override persisted its own marker status
            static::assertSame(ScheduledTaskDefinition::STATUS_SKIPPED, $payloads[1]['status']);
        });
    }

    public function testExecuteCallableRunsWithoutScheduleWhenThereIsNoTaskId(): void
    {
        $repository = new StaticEntityRepository([]);
        $executor = new ScheduledTaskExecutor($repository, static::createStub(LoggerInterface::class), new MockClock());
        $runs = 0;

        $executor->executeCallable(null, 'test.callable', false, static function () use (&$runs): void {
            ++$runs;
        });

        static::assertSame(1, $runs);
        static::assertSame([], $repository->updates);
    }

    public function testExecuteCallableMarksRunningAndReschedulesByRunInterval(): void
    {
        $now = new \DateTimeImmutable('2026-06-08 12:00:00');
        $entity = $this->createEntity('task-id', ScheduledTaskDefinition::STATUS_QUEUED, new \DateTimeImmutable('2026-06-08 11:59:00'), 300);

        $repository = new StaticEntityRepository([new ScheduledTaskCollection([$entity])]);
        $executor = new ScheduledTaskExecutor($repository, static::createStub(LoggerInterface::class), new MockClock($now));
        $runs = 0;

        $executor->executeCallable('task-id', 'test.callable', false, static function () use (&$runs): void {
            ++$runs;
        });

        static::assertSame(1, $runs);

        $payloads = $repository->getPayloads(StaticEntityRepository::UPDATE);
        static::assertSame(['id' => 'task-id', 'status' => ScheduledTaskDefinition::STATUS_RUNNING], $payloads[0]);
        static::assertSame(ScheduledTaskDefinition::STATUS_SCHEDULED, $payloads[1]['status']);
        static::assertEquals($now, $payloads[1]['lastExecutionTime']);
        static::assertEquals(new \DateTimeImmutable('2026-06-08 12:04:00'), $payloads[1]['nextExecutionTime']);
    }

    public function testExecuteCallableReschedulesAtTheGivenNextExecutionTimeAndNeverInThePast(): void
    {
        $now = new \DateTimeImmutable('2026-06-08 12:00:00');
        $entity = $this->createEntity('task-id', ScheduledTaskDefinition::STATUS_QUEUED, new \DateTimeImmutable('2026-06-08 11:59:00'), 300);

        $repository = new StaticEntityRepository([
            new ScheduledTaskCollection([$entity]),
            new ScheduledTaskCollection([$entity]),
        ]);
        $executor = new ScheduledTaskExecutor($repository, static::createStub(LoggerInterface::class), new MockClock($now));
        $future = new \DateTimeImmutable('2026-06-08 18:30:00');

        $executor->executeCallable('task-id', 'test.callable', false, static function (): void {
        }, static fn (ScheduledTaskEntity $taskEntity): \DateTimeInterface => $future);

        $entity->setStatus(ScheduledTaskDefinition::STATUS_QUEUED);
        $executor->executeCallable('task-id', 'test.callable', false, static function (): void {
        }, static fn (ScheduledTaskEntity $taskEntity): \DateTimeInterface => new \DateTimeImmutable('2026-06-01 00:00:00'));

        $payloads = $repository->getPayloads(StaticEntityRepository::UPDATE);
        static::assertSame($future, $payloads[1]['nextExecutionTime']);
        static::assertEquals($now, $payloads[3]['nextExecutionTime'], 'A next execution time in the past is moved to now');
    }

    public function testExecuteCallableLogsAndReschedulesAFailureWhenRescheduleOnFailureIsSet(): void
    {
        $entity = $this->createEntity('task-id', ScheduledTaskDefinition::STATUS_QUEUED);
        $repository = new StaticEntityRepository([new ScheduledTaskCollection([$entity])]);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            'Scheduled task failed with: boom',
            static::callback(static fn (array $context): bool => $context['scheduledTask'] === 'test.callable'),
        );

        $executor = new ScheduledTaskExecutor($repository, $logger, new MockClock());

        $executor->executeCallable('task-id', 'test.callable', true, static function (): void {
            throw new \RuntimeException('boom');
        });

        static::assertSame(
            [ScheduledTaskDefinition::STATUS_RUNNING, ScheduledTaskDefinition::STATUS_SCHEDULED],
            array_column($repository->getPayloads(StaticEntityRepository::UPDATE), 'status'),
        );
    }

    public function testExecuteCallableMarksTheTaskFailedAndRethrowsWithoutRescheduleOnFailure(): void
    {
        $entity = $this->createEntity('task-id', ScheduledTaskDefinition::STATUS_QUEUED);
        $repository = new StaticEntityRepository([new ScheduledTaskCollection([$entity])]);
        $executor = new ScheduledTaskExecutor($repository, static::createStub(LoggerInterface::class), new MockClock());
        $failure = new \RuntimeException('boom');

        try {
            $executor->executeCallable('task-id', 'test.callable', false, static function () use ($failure): void {
                throw $failure;
            });
            static::fail('The failure of the task has to be rethrown');
        } catch (\RuntimeException $e) {
            static::assertSame($failure, $e);
        }

        static::assertSame(
            [ScheduledTaskDefinition::STATUS_RUNNING, ScheduledTaskDefinition::STATUS_FAILED],
            array_column($repository->getPayloads(StaticEntityRepository::UPDATE), 'status'),
        );
    }

    /**
     * @param StaticEntityRepository<ScheduledTaskCollection> $repository
     */
    private function createHandler(EntityRepository $repository, ?MockClock $clock = null, ?\Throwable $throw = null): TestExecutorHandler
    {
        $handler = new TestExecutorHandler($repository, static::createStub(LoggerInterface::class), $throw);
        $handler->setClock($clock ?? new MockClock());

        return $handler;
    }

    private function createTask(): TestExecutorTask
    {
        $task = new TestExecutorTask();
        $task->setTaskId(Uuid::randomHex());

        return $task;
    }

    private function createEntity(
        ?string $id,
        string $status,
        ?\DateTimeInterface $nextExecutionTime = null,
        int $runInterval = 300,
    ): ScheduledTaskEntity {
        $entity = new ScheduledTaskEntity();
        $entity->setId($id ?? Uuid::randomHex());
        $entity->setStatus($status);
        $entity->setRunInterval($runInterval);
        $entity->setNextExecutionTime($nextExecutionTime ?? new \DateTimeImmutable());

        return $entity;
    }
}

/**
 * @internal
 */
#[Package('framework')]
class TestExecutorTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'test.executor';
    }

    public static function getDefaultInterval(): int
    {
        return 300;
    }
}

/**
 * @internal
 */
#[Package('framework')]
class TestRescheduleExecutorTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'test.executor.reschedule';
    }

    public static function getDefaultInterval(): int
    {
        return 300;
    }

    public static function shouldRescheduleOnFailure(): bool
    {
        return true;
    }
}

/**
 * @internal
 */
#[Package('framework')]
class TestExecutorHandler extends ScheduledTaskHandler
{
    public bool $wasCalled = false;

    /**
     * @param EntityRepository<ScheduledTaskCollection> $scheduledTaskRepository
     */
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        LoggerInterface $logger,
        private readonly ?\Throwable $throw = null,
    ) {
        parent::__construct($scheduledTaskRepository, $logger);
    }

    public function run(): void
    {
        $this->wasCalled = true;

        if ($this->throw !== null) {
            throw $this->throw;
        }
    }
}

/**
 * @internal
 */
#[Package('framework')]
class TestDynamicExecutorHandler extends ScheduledTaskHandler implements DynamicallyScheduledTaskHandler
{
    /**
     * @param EntityRepository<ScheduledTaskCollection> $scheduledTaskRepository
     */
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        LoggerInterface $logger,
        private readonly ?\DateTimeInterface $nextExecutionTime,
    ) {
        parent::__construct($scheduledTaskRepository, $logger);
    }

    public function run(): void
    {
    }

    public function getNextExecutionTime(ScheduledTask $task, ScheduledTaskEntity $taskEntity): ?\DateTimeInterface
    {
        return $this->nextExecutionTime;
    }
}

/**
 * @internal
 *
 * @deprecated tag:v6.8.0 - test fixture for the legacy rescheduleTask() override BC bridge; remove with the hook
 */
#[Package('framework')]
class TestLegacyRescheduleHandler extends ScheduledTaskHandler
{
    public function run(): void
    {
    }

    protected function rescheduleTask(ScheduledTask $task, ScheduledTaskEntity $taskEntity): void
    {
        $this->scheduledTaskRepository->update([
            [
                'id' => $task->getTaskId(),
                'status' => ScheduledTaskDefinition::STATUS_SKIPPED,
            ],
        ], Context::createCLIContext());
    }
}
