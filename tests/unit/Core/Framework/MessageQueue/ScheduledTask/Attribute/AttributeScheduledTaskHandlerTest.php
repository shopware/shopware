<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\AttributeScheduledTask;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\AttributeScheduledTaskHandler;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\AttributeScheduledTaskRegistry;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskDefinition;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskEntity;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskExecutor;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute\_fixtures\AttributeTasks;
use Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute\_fixtures\DynamicTask;
use Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute\_fixtures\InvokableTask;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AttributeScheduledTaskHandler::class)]
class AttributeScheduledTaskHandlerTest extends TestCase
{
    public function testRunsTheQueuedTaskAndReschedulesIt(): void
    {
        $entity = new ScheduledTaskEntity();
        $entity->setId('task-id');
        $entity->setStatus(ScheduledTaskDefinition::STATUS_QUEUED);
        $entity->setRunInterval(300);
        $entity->setNextExecutionTime(new \DateTimeImmutable('2026-06-08 11:59:00'));

        $repository = new StaticEntityRepository([new ScheduledTaskCollection([$entity])]);
        $task = new InvokableTask();

        $handler = new AttributeScheduledTaskHandler(
            AttributeTasks::createRegistry(invokableTask: $task),
            new ScheduledTaskExecutor($repository, new NullLogger(), new MockClock('2026-06-08 12:00:00')),
            new NullLogger(),
        );

        $handler(new AttributeScheduledTask(InvokableTask::class, 'test.invokable', 'task-id'));

        static::assertSame(1, $task->runs);
        static::assertSame(
            [ScheduledTaskDefinition::STATUS_RUNNING, ScheduledTaskDefinition::STATUS_SCHEDULED],
            array_column($repository->getPayloads(StaticEntityRepository::UPDATE), 'status'),
        );
    }

    public function testReschedulesADynamicallyScheduledTaskAtItsOwnNextExecutionTime(): void
    {
        $entity = new ScheduledTaskEntity();
        $entity->setId('task-id');
        $entity->setStatus(ScheduledTaskDefinition::STATUS_QUEUED);
        $entity->setRunInterval(3600);
        $entity->setNextExecutionTime(new \DateTimeImmutable('2026-06-08 11:59:00'));

        $repository = new StaticEntityRepository([new ScheduledTaskCollection([$entity])]);
        $nextExecutionTime = new \DateTimeImmutable('2026-06-08 18:30:00');

        $locator = new Container();
        $locator->set(DynamicTask::class, new DynamicTask($nextExecutionTime));

        $handler = new AttributeScheduledTaskHandler(
            new AttributeScheduledTaskRegistry(
                [DynamicTask::class => ['name' => 'test.dynamic', 'interval' => 3600, 'rescheduleOnFailure' => false, 'method' => '__invoke']],
                $locator,
                new ParameterBag(),
            ),
            new ScheduledTaskExecutor($repository, new NullLogger(), new MockClock('2026-06-08 12:00:00')),
            new NullLogger(),
        );

        $handler(new AttributeScheduledTask(DynamicTask::class, 'test.dynamic', 'task-id'));

        $payloads = $repository->getPayloads(StaticEntityRepository::UPDATE);
        static::assertSame(ScheduledTaskDefinition::STATUS_SCHEDULED, $payloads[1]['status']);
        static::assertSame($nextExecutionTime, $payloads[1]['nextExecutionTime'], 'The task decides its next run, not the run interval');
    }

    public function testRunsTheTaskWithoutScheduleWhenTheMessageHasNoTaskId(): void
    {
        $repository = StaticEntityRepository::of(ScheduledTaskCollection::class, []);
        $task = new InvokableTask();

        $handler = new AttributeScheduledTaskHandler(
            AttributeTasks::createRegistry(invokableTask: $task),
            new ScheduledTaskExecutor($repository, new NullLogger(), new MockClock()),
            new NullLogger(),
        );

        $handler(new AttributeScheduledTask(InvokableTask::class, 'test.invokable'));

        static::assertSame(1, $task->runs);
        static::assertSame([], $repository->getPayloads(StaticEntityRepository::UPDATE));
    }

    public function testSkipsAndWarnsWhenTheTaskIsNotRegisteredOnThisWorker(): void
    {
        $repository = StaticEntityRepository::of(ScheduledTaskCollection::class, []);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(static::stringContains('Removed\Task'));

        $handler = new AttributeScheduledTaskHandler(
            AttributeTasks::createRegistry(),
            new ScheduledTaskExecutor($repository, new NullLogger(), new MockClock()),
            $logger,
        );

        $handler(new AttributeScheduledTask('Removed\Task', 'removed.task', 'task-id'));

        static::assertSame([], $repository->getPayloads(StaticEntityRepository::UPDATE));
    }
}
