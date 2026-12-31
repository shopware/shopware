<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Scheduler;

use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Constraint\StringStartsWith;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Metric\MinResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\MessageQueueException;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskDefinition;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskEntity;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskExecutor;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Scheduler\TaskScheduler;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TaskScheduler::class)]
class TaskSchedulerTest extends TestCase
{
    /**
     * @param AggregationResult[] $aggregationResult
     */
    #[DataProvider('providerGetNextExecutionTime')]
    #[DisabledFeatures(['v6.8.0.0'])]
    public function testGetNextExecutionTime(array $aggregationResult, ?\DateTime $time): void
    {
        $scheduledTaskRepository = StaticEntityRepository::of(ScheduledTaskCollection::class, [new AggregationResultCollection($aggregationResult)]);

        $scheduler = new TaskScheduler(
            $scheduledTaskRepository,
            static::createStub(MessageBusInterface::class),
            new ParameterBag(),
            new Logger('test'),
            12,
            new NativeClock()
        );

        static::assertEquals(
            $time,
            $scheduler->getNextExecutionTime()
        );
    }

    /**
     * @return iterable<array<AggregationResult[]|\DateTime|null>>
     */
    public static function providerGetNextExecutionTime(): iterable
    {
        yield [
            [],
            null,
        ];

        yield [
            [new TermsResult('nextExecutionTime', [])],
            null,
        ];

        yield [
            [new MinResult('nextExecutionTime', null)],
            null,
        ];

        yield [
            [new MinResult('nextExecutionTime', '2021-01-01T00:00:00+00:00')],
            new \DateTime('2021-01-01T00:00:00+00:00'),
        ];
    }

    /**
     * @param AggregationResult[] $aggregationResult
     */
    #[DataProvider('providerGetMinRunInterval')]
    public function testGetMinRunInterval(array $aggregationResult, ?int $time): void
    {
        $scheduledTaskRepository = StaticEntityRepository::of(ScheduledTaskCollection::class, [new AggregationResultCollection($aggregationResult)]);

        $scheduler = new TaskScheduler(
            $scheduledTaskRepository,
            static::createStub(MessageBusInterface::class),
            new ParameterBag(),
            new Logger('test'),
            12,
            new NativeClock()
        );

        static::assertSame(
            $time,
            $scheduler->getMinRunInterval()
        );
    }

    /**
     * @return iterable<array<AggregationResult[]|int|null>>
     */
    public static function providerGetMinRunInterval(): iterable
    {
        yield [
            [],
            null,
        ];

        yield [
            [new TermsResult('runInterval', [])],
            null,
        ];

        yield [
            [new MinResult('runInterval', null)],
            null,
        ];

        yield [
            [new MinResult('runInterval', 100)],
            100,
        ];
    }

    public function testScheduleNothingMatches(): void
    {
        $scheduledTaskRepository = $this->createMock(EntityRepository::class);
        $scheduledTaskRepository->expects($this->never())->method('update');

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');
        $scheduler = new TaskScheduler(
            $scheduledTaskRepository,
            $bus,
            new ParameterBag(),
            new Logger('test'),
            12,
            new NativeClock()
        );

        $scheduler->queueScheduledTasks();
    }

    public function testScheduleShouldNotRunTask(): void
    {
        $scheduledTaskRepository = $this->createMock(EntityRepository::class);

        $scheduledTask = new ScheduledTaskEntity();

        $nextExecutionTime = new \DateTimeImmutable();
        $nextExecutionTime = $nextExecutionTime->modify(\sprintf('-%d seconds', TestScheduledTask::getDefaultInterval() + 100));

        $scheduledTask->setId('1');
        $scheduledTask->setRunInterval(TestScheduledTask::getDefaultInterval());
        $scheduledTask->setNextExecutionTime($nextExecutionTime);
        $scheduledTask->setScheduledTaskClass(TestScheduledTask::class);
        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturn(new ScheduledTaskCollection([$scheduledTask]));
        $scheduledTaskRepository->expects($this->once())->method('search')->willReturn($result);
        $scheduledTaskRepository->expects($this->once())->method('update')->willReturnCallback(static function (array $data, Context $context): EntityWrittenContainerEvent {
            static::assertCount(1, $data);
            $data = $data[0];
            static::assertArrayHasKey('id', $data);
            static::assertArrayHasKey('nextExecutionTime', $data);
            static::assertArrayHasKey('status', $data);
            static::assertSame('1', $data['id']);
            static::assertSame(ScheduledTaskDefinition::STATUS_SKIPPED, $data['status']);

            return new EntityWrittenContainerEvent($context, new NestedEventCollection(), []);
        });

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');
        $scheduler = new TaskScheduler(
            $scheduledTaskRepository,
            $bus,
            new ParameterBag([
                'shopware.test.active' => false,
            ]),
            new Logger('test'),
            12,
            new NativeClock()
        );

        $scheduler->queueScheduledTasks();
    }

    public function testSkippedMaintenanceTaskIsRescheduledIntoTheMaintenanceWindow(): void
    {
        $scheduledTask = new ScheduledTaskEntity();
        $scheduledTask->setId('1');
        $scheduledTask->setName(TestDailyScheduledTask::getTaskName());
        $scheduledTask->setRunInterval(TestDailyScheduledTask::getDefaultInterval());
        $scheduledTask->setNextExecutionTime(new \DateTimeImmutable('2026-06-08 12:00:00'));
        $scheduledTask->setScheduledTaskClass(TestDailyScheduledTask::class);

        $scheduledTaskRepository = new StaticEntityRepository([new ScheduledTaskCollection([$scheduledTask])]);
        $clock = new MockClock(new \DateTimeImmutable('2026-06-08 12:00:00'));

        $scheduler = new TaskScheduler(
            $scheduledTaskRepository,
            static::createStub(MessageBusInterface::class),
            new ParameterBag(),
            new Logger('test'),
            12,
            $clock,
            new ScheduledTaskExecutor($scheduledTaskRepository, new Logger('test'), $clock, 3, [TestDailyScheduledTask::getTaskName()]),
        );

        $scheduler->queueScheduledTasks();

        $payloads = $scheduledTaskRepository->getPayloads(StaticEntityRepository::UPDATE);
        static::assertSame(ScheduledTaskDefinition::STATUS_SKIPPED, $payloads[0]['status']);
        static::assertEquals(new \DateTimeImmutable('2026-06-10 03:00:00'), $payloads[0]['nextExecutionTime']);
    }

    #[DataProvider('providerScheduledTaskQueues')]
    public function testScheduledTaskQueues(bool $shouldSchedule): void
    {
        $scheduledTask = new ScheduledTaskEntity();
        $scheduledTask->setId('1');
        $scheduledTask->setRunInterval(TestScheduledTask::getDefaultInterval());
        $scheduledTask->setNextExecutionTime(new \DateTimeImmutable());
        $scheduledTask->setScheduledTaskClass(TestScheduledTask::class);

        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturn(new ScheduledTaskCollection([$scheduledTask]));

        $scheduledTaskRepository = $this->createMock(EntityRepository::class);
        $scheduledTaskRepository
            ->method('search')
            ->willReturn($result);

        $scheduledTaskRepository
            ->expects($this->once())
            ->method('update')
            ->willReturnCallback(static function (array $data, Context $context) use ($shouldSchedule): EntityWrittenContainerEvent {
                static::assertCount(1, $data);
                $data = $data[0];
                static::assertArrayHasKey('status', $data);
                static::assertArrayHasKey('id', $data);
                $status = $data['status'];
                static::assertSame($shouldSchedule ? ScheduledTaskDefinition::STATUS_QUEUED : ScheduledTaskDefinition::STATUS_SKIPPED, $status);
                static::assertSame('1', $data['id']);

                return new EntityWrittenContainerEvent($context, new NestedEventCollection(), []);
            });

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($shouldSchedule ? $this->once() : $this->never())->method('dispatch')->willReturnCallback(static function ($message): Envelope {
            static::assertInstanceOf(TestScheduledTask::class, $message);

            return new Envelope($message);
        });

        $scheduler = new TaskScheduler(
            $scheduledTaskRepository,
            $bus,
            new ParameterBag(['shopware.test.active' => $shouldSchedule]),
            new Logger('test'),
            12,
            new NativeClock()
        );

        $scheduler->queueScheduledTasks();
    }

    /**
     * @return iterable<array{0: bool}>
     */
    public static function providerScheduledTaskQueues(): iterable
    {
        yield [true];
        yield [false];
    }

    public function testScheduleWithInvalidClass(): void
    {
        $scheduledTask = new ScheduledTaskEntity();
        $scheduledTask->setId('1');
        /** @phpstan-ignore argument.type (wrong class string is needed for test case) */
        $scheduledTask->setScheduledTaskClass(ScheduledTaskEntity::class);

        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturn(new ScheduledTaskCollection([$scheduledTask]));

        $scheduledTaskRepository = static::createStub(EntityRepository::class);
        $scheduledTaskRepository
            ->method('search')
            ->willReturn($result);

        $scheduler = new TaskScheduler(
            $scheduledTaskRepository,
            static::createStub(MessageBusInterface::class),
            new ParameterBag(),
            new Logger('test'),
            12,
            new NativeClock()
        );

        static::expectExceptionObject(MessageQueueException::scheduledTaskDoesNotImplementInterface(ScheduledTaskEntity::class));
        $scheduler->queueScheduledTasks();
    }

    public function testScheduleWithUnknownClassIsHandledGracefully(): void
    {
        $scheduledTask = new ScheduledTaskEntity();
        $scheduledTask->setId('1');
        /** @phpstan-ignore argument.type (wrong class string is needed for test case) */
        $scheduledTask->setScheduledTaskClass('foo');

        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturn(new ScheduledTaskCollection([$scheduledTask]));

        $scheduledTaskRepository = static::createStub(EntityRepository::class);
        $scheduledTaskRepository
            ->method('search')
            ->willReturn($result);

        $logger = $this->createMock(Logger::class);
        $logger->expects($this->once())->method('warning')
            ->with(new StringStartsWith('Scheduled task class "foo" does not exist'));

        $scheduler = new TaskScheduler(
            $scheduledTaskRepository,
            static::createStub(MessageBusInterface::class),
            new ParameterBag(),
            $logger,
            12,
            new NativeClock()
        );

        $scheduler->queueScheduledTasks();
    }
}

/**
 * @internal
 */
class TestScheduledTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'shopware.test';
    }

    public static function getDefaultInterval(): int
    {
        return 20;
    }

    public static function shouldRun(ParameterBagInterface $bag): bool
    {
        return (bool) $bag->get('shopware.test.active');
    }
}

/**
 * @internal
 */
class TestDailyScheduledTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'shopware.test.daily';
    }

    public static function getDefaultInterval(): int
    {
        return self::DAILY;
    }

    public static function shouldRun(ParameterBagInterface $bag): bool
    {
        return false;
    }
}
