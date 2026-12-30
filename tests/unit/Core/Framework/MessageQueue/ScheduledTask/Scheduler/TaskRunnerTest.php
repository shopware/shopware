<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Scheduler;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\MessageQueueException;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\AttributeScheduledTaskHandler;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\AttributeScheduledTaskRegistry;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskDefinition;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskEntity;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskExecutor;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Scheduler\TaskRunner;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute\_fixtures\AttributeTasks;
use Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute\_fixtures\InvokableTask;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TaskRunner::class)]
class TaskRunnerTest extends TestCase
{
    public function testNonExistingTask(): void
    {
        $scheduledTaskRepository = new StaticEntityRepository([new ScheduledTaskCollection()]);
        $taskRunner = $this->createTaskRunner([], $scheduledTaskRepository, AttributeTasks::createRegistry());

        $this->expectExceptionObject(MessageQueueException::cannotFindTaskByName('non-existing-task'));
        $taskRunner->runSingleTask('non-existing-task', Context::createDefaultContext());
    }

    public function testRunTaskTriggersHandler(): void
    {
        $handler = new TestTaskHandler();
        $handler2 = new TestTask2Handler();
        $invalid = $this->createMock(StaticEntityRepository::class);
        $invalid->expects($this->never())->method(static::anything());

        $taskRunner = $this->createTaskRunner([$handler, $handler2, $invalid], $this->getRepository(), AttributeTasks::createRegistry());
        $taskRunner->runSingleTask('task-id', Context::createDefaultContext());

        static::assertTrue($handler->called);
        static::assertFalse($handler2->called);
    }

    public function testRunsAnAttributeTaskAndReschedulesIt(): void
    {
        $scheduledTask = new ScheduledTaskEntity();
        $scheduledTask->setId('task-id');
        $scheduledTask->setStatus(ScheduledTaskDefinition::STATUS_QUEUED);
        $scheduledTask->setRunInterval(86400);
        $scheduledTask->setNextExecutionTime(new \DateTimeImmutable());
        $scheduledTask->setScheduledTaskClass(InvokableTask::class);

        // the first search finds the task by name, the second one is the executor loading it by id
        $repository = new StaticEntityRepository([
            new ScheduledTaskCollection([$scheduledTask]),
            new ScheduledTaskCollection([$scheduledTask]),
        ]);
        $task = new InvokableTask();

        $taskRunner = $this->createTaskRunner([], $repository, AttributeTasks::createRegistry(invokableTask: $task));
        $taskRunner->runSingleTask('test.invokable', Context::createDefaultContext());

        static::assertSame(1, $task->runs);
        static::assertSame(
            [ScheduledTaskDefinition::STATUS_QUEUED, ScheduledTaskDefinition::STATUS_RUNNING, ScheduledTaskDefinition::STATUS_SCHEDULED],
            array_column($repository->getPayloads(StaticEntityRepository::UPDATE), 'status'),
        );
    }

    /**
     * @param iterable<object> $handlers
     * @param StaticEntityRepository<ScheduledTaskCollection> $repository
     */
    private function createTaskRunner(iterable $handlers, StaticEntityRepository $repository, AttributeScheduledTaskRegistry $attributeTasks): TaskRunner
    {
        return new TaskRunner(
            $handlers,
            $repository,
            new NativeClock(),
            $attributeTasks,
            new AttributeScheduledTaskHandler(
                $attributeTasks,
                new ScheduledTaskExecutor($repository, new NullLogger(), new NativeClock()),
                new NullLogger(),
            ),
        );
    }

    /**
     * @return StaticEntityRepository<ScheduledTaskCollection>
     */
    private function getRepository(): StaticEntityRepository
    {
        $task = new ScheduledTaskEntity();
        $task->setId('task-id');
        $task->setScheduledTaskClass(TestTask::class);

        return new StaticEntityRepository([new ScheduledTaskCollection([$task])]);
    }
}

/**
 * @internal
 */
class TestTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'test.task';
    }

    public static function getDefaultInterval(): int
    {
        return 60;
    }
}

/**
 * @internal
 *
 * @final
 */
#[AsMessageHandler(handles: TestTask::class)]
class TestTaskHandler extends ScheduledTaskHandler
{
    public bool $called = false;

    public function __construct()
    {
    }

    public function __invoke(ScheduledTask $task): void
    {
        $this->run();
    }

    public function run(): void
    {
        $this->called = true;
    }
}

/**
 * @internal
 *
 * @final
 */
#[AsMessageHandler]
class TestTask2Handler extends ScheduledTaskHandler
{
    public bool $called = false;

    public function __construct()
    {
    }

    public function __invoke(ScheduledTask $task): void
    {
        $this->run();
    }

    public function run(): void
    {
        $this->called = true;
    }
}
