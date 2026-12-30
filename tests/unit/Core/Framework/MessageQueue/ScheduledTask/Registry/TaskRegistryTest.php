<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Registry;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cleanup\CleanupCartTask;
use Shopware\Core\Content\Sitemap\ScheduledTask\SitemapGenerateTask;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\AttributeScheduledTaskRegistry;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Registry\TaskRegistry;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskDefinition;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute\_fixtures\AttributeTasks;
use Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute\_fixtures\ConditionalTask;
use Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute\_fixtures\InvokableTask;
use Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Scheduler\TestScheduledTask;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TaskRegistry::class)]
class TaskRegistryTest extends TestCase
{
    /**
     * @var EntityRepository<ScheduledTaskCollection>&MockObject
     */
    private EntityRepository $scheduleTaskRepository;

    protected function setUp(): void
    {
        $this->scheduleTaskRepository = $this->createMock(EntityRepository::class);
    }

    public function testNewTasksAreCreated(): void
    {
        $this->scheduleTaskRepository->expects($this->never())->method('search');

        $tasks = [new TestScheduledTask(), new SitemapGenerateTask(), new CleanupCartTask()];
        $parameterBag = new ParameterBag([
            'shopware.test.active' => true,
            'shopware.sitemap.scheduled_task.enabled' => false,
        ]);

        $registeredTask = new ScheduledTaskEntity();

        $registeredTask->setId('1');
        $registeredTask->setName(CleanupCartTask::getTaskName());
        $registeredTask->setRunInterval(CleanupCartTask::getDefaultInterval());
        $registeredTask->setDefaultRunInterval(CleanupCartTask::getDefaultInterval());
        $registeredTask->setStatus(ScheduledTaskDefinition::STATUS_SCHEDULED);
        $registeredTask->setNextExecutionTime(new \DateTimeImmutable());
        $registeredTask->setScheduledTaskClass(CleanupCartTask::class);

        $staticRepository = new StaticEntityRepository([
            new ScheduledTaskCollection([$registeredTask]),
        ]);

        (new TaskRegistry($tasks, $staticRepository, $parameterBag, new NativeClock(), new AttributeScheduledTaskRegistry([], new Container(), new ParameterBag())))->registerTasks();

        static::assertSame(
            [
                [
                    [
                        'name' => TestScheduledTask::getTaskName(),
                        'scheduledTaskClass' => TestScheduledTask::class,
                        'runInterval' => TestScheduledTask::getDefaultInterval(),
                        'defaultRunInterval' => TestScheduledTask::getDefaultInterval(),
                        'status' => ScheduledTaskDefinition::STATUS_SCHEDULED,
                    ],
                ],
                [
                    [
                        'name' => SitemapGenerateTask::getTaskName(),
                        'scheduledTaskClass' => SitemapGenerateTask::class,
                        'runInterval' => SitemapGenerateTask::getDefaultInterval(),
                        'defaultRunInterval' => SitemapGenerateTask::getDefaultInterval(),
                        'status' => ScheduledTaskDefinition::STATUS_SKIPPED,
                    ],
                ],
            ],
            $staticRepository->creates
        );
    }

    public function testInvalidTasksAreDeleted(): void
    {
        $parameterBag = new ParameterBag([]);

        $registry = new TaskRegistry([], $this->scheduleTaskRepository, $parameterBag, new NativeClock(), new AttributeScheduledTaskRegistry([], new Container(), new ParameterBag()));

        $registeredTask = new ScheduledTaskEntity();

        $registeredTask->setId('deletedId');
        $registeredTask->setName(CleanupCartTask::getTaskName());
        $registeredTask->setRunInterval(CleanupCartTask::getDefaultInterval());
        $registeredTask->setDefaultRunInterval(CleanupCartTask::getDefaultInterval());
        $registeredTask->setStatus(ScheduledTaskDefinition::STATUS_SCHEDULED);
        $registeredTask->setNextExecutionTime(new \DateTimeImmutable());
        /** @phpstan-ignore argument.type (wrong class string is needed for test case) */
        $registeredTask->setScheduledTaskClass('InvalidClass');
        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturn(new ScheduledTaskCollection([$registeredTask]));
        $this->scheduleTaskRepository->expects($this->once())->method('search')->willReturn($result);
        $this->scheduleTaskRepository->expects($this->never())->method('update');
        $this->scheduleTaskRepository->expects($this->never())->method('create');
        $this->scheduleTaskRepository->expects($this->once())->method('delete')->with([
            [
                'id' => 'deletedId',
            ],
        ], Context::createDefaultContext());

        $registry->registerTasks();
    }

    public function testQueuedOrScheduledTasksShouldBecomeSkipped(): void
    {
        $tasks = [new TestScheduledTask(), new SitemapGenerateTask()];

        // passing these parameters so these task shouldRun return false
        $parameterBag = new ParameterBag([
            'shopware.test.active' => false,
            'shopware.sitemap.scheduled_task.enabled' => false,
        ]);

        $registry = new TaskRegistry($tasks, $this->scheduleTaskRepository, $parameterBag, new NativeClock(), new AttributeScheduledTaskRegistry([], new Container(), new ParameterBag()));

        $queuedTask = new ScheduledTaskEntity();
        $scheduledTask = new ScheduledTaskEntity();

        $queuedTask->setId('queuedTask');
        $queuedTask->setName(TestScheduledTask::getTaskName());
        $queuedTask->setRunInterval(TestScheduledTask::getDefaultInterval());
        $queuedTask->setDefaultRunInterval(TestScheduledTask::getDefaultInterval());
        $queuedTask->setStatus(ScheduledTaskDefinition::STATUS_QUEUED);
        $queuedTask->setNextExecutionTime(new \DateTimeImmutable());
        $queuedTask->setScheduledTaskClass(TestScheduledTask::class);

        $scheduledTask->setId('scheduledTask');
        $scheduledTask->setName(SitemapGenerateTask::getTaskName());
        $scheduledTask->setRunInterval(SitemapGenerateTask::getDefaultInterval());
        $scheduledTask->setDefaultRunInterval(SitemapGenerateTask::getDefaultInterval());
        $scheduledTask->setStatus(ScheduledTaskDefinition::STATUS_SCHEDULED);
        $scheduledTask->setNextExecutionTime(new \DateTimeImmutable());
        $scheduledTask->setScheduledTaskClass(SitemapGenerateTask::class);

        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturn(new ScheduledTaskCollection([$queuedTask, $scheduledTask]));

        $this->scheduleTaskRepository->expects($this->once())->method('search')->willReturn($result);

        $this->scheduleTaskRepository->expects($this->exactly(1))->method('update')->willReturnCallback(static function (array $data, Context $context): EntityWrittenContainerEvent {
            static::assertCount(2, $data);

            static::assertIsArray($data[0]);
            static::assertIsArray($data[1]);

            [$queueTaskPayload, $scheduledTaskPayload] = $data;

            static::assertArrayHasKey('status', $queueTaskPayload);
            static::assertArrayHasKey('status', $scheduledTaskPayload);
            static::assertArrayHasKey('id', $queueTaskPayload);
            static::assertArrayHasKey('id', $scheduledTaskPayload);
            static::assertSame(ScheduledTaskDefinition::STATUS_SKIPPED, $queueTaskPayload['status']);
            static::assertSame('queuedTask', $queueTaskPayload['id']);
            static::assertSame(ScheduledTaskDefinition::STATUS_SKIPPED, $scheduledTaskPayload['status']);
            static::assertSame('scheduledTask', $scheduledTaskPayload['id']);

            return new EntityWrittenContainerEvent($context, new NestedEventCollection(), []);
        });

        $this->scheduleTaskRepository->expects($this->never())->method('delete');
        $this->scheduleTaskRepository->expects($this->never())->method('create');

        $registry->registerTasks();
    }

    public function testQueuedOrSkippedTasksShouldBecomeScheduled(): void
    {
        $tasks = [new TestScheduledTask(), new SitemapGenerateTask()];

        // passing these parameters so these task shouldRun return true
        $parameterBag = new ParameterBag([
            'shopware.test.active' => true,
            'shopware.sitemap.scheduled_task.enabled' => true,
        ]);

        $registry = new TaskRegistry($tasks, $this->scheduleTaskRepository, $parameterBag, new NativeClock(), new AttributeScheduledTaskRegistry([], new Container(), new ParameterBag()));

        $queuedTask = new ScheduledTaskEntity();
        $skippedTask = new ScheduledTaskEntity();

        $queuedTask->setId('queuedTask');
        $queuedTask->setName(TestScheduledTask::getTaskName());
        $queuedTask->setRunInterval(TestScheduledTask::getDefaultInterval());
        $queuedTask->setDefaultRunInterval(TestScheduledTask::getDefaultInterval());
        $queuedTask->setStatus(ScheduledTaskDefinition::STATUS_QUEUED);
        $queuedTask->setNextExecutionTime(new \DateTimeImmutable());
        $queuedTask->setScheduledTaskClass(TestScheduledTask::class);

        $skippedTask->setId('skippedTask');
        $skippedTask->setName(SitemapGenerateTask::getTaskName());
        $skippedTask->setRunInterval(SitemapGenerateTask::getDefaultInterval());
        $skippedTask->setDefaultRunInterval(SitemapGenerateTask::getDefaultInterval());
        $skippedTask->setStatus(ScheduledTaskDefinition::STATUS_SKIPPED);
        $skippedTask->setNextExecutionTime(new \DateTimeImmutable());
        $skippedTask->setScheduledTaskClass(SitemapGenerateTask::class);

        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturn(new ScheduledTaskCollection([$queuedTask, $skippedTask]));

        $this->scheduleTaskRepository->expects($this->once())->method('search')->willReturn($result);

        $this->scheduleTaskRepository->expects($this->exactly(1))->method('update')->willReturnCallback(static function (array $data, Context $context): EntityWrittenContainerEvent {
            static::assertCount(2, $data);

            static::assertIsArray($data[0]);
            static::assertIsArray($data[1]);

            [$queueTaskPayload, $skippedTaskPayload] = $data;

            static::assertArrayHasKey('status', $queueTaskPayload);
            static::assertArrayHasKey('status', $skippedTaskPayload);
            static::assertArrayHasKey('id', $queueTaskPayload);
            static::assertArrayHasKey('id', $skippedTaskPayload);
            static::assertSame(ScheduledTaskDefinition::STATUS_SCHEDULED, $queueTaskPayload['status']);
            static::assertSame('queuedTask', $queueTaskPayload['id']);
            static::assertSame(ScheduledTaskDefinition::STATUS_SCHEDULED, $skippedTaskPayload['status']);
            static::assertSame('skippedTask', $skippedTaskPayload['id']);

            return new EntityWrittenContainerEvent($context, new NestedEventCollection(), []);
        });

        $this->scheduleTaskRepository->expects($this->never())->method('delete');
        $this->scheduleTaskRepository->expects($this->never())->method('create');

        $registry->registerTasks();
    }

    public function testDefaultRunIntervalIsUpdatedIfItChanged(): void
    {
        $tasks = [new CleanupCartTask()];

        $registry = new TaskRegistry($tasks, $this->scheduleTaskRepository, new ParameterBag([]), new NativeClock(), new AttributeScheduledTaskRegistry([], new Container(), new ParameterBag()));

        $taskEntity = new ScheduledTaskEntity();
        $taskEntity->setId('cleanupTask');
        $taskEntity->setName(CleanupCartTask::getTaskName());
        $taskEntity->setRunInterval(10);
        $taskEntity->setDefaultRunInterval(20);
        $taskEntity->setStatus(ScheduledTaskDefinition::STATUS_SCHEDULED);
        $taskEntity->setNextExecutionTime(new \DateTimeImmutable());
        $taskEntity->setScheduledTaskClass(CleanupCartTask::class);

        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturn(new ScheduledTaskCollection([$taskEntity]));

        $this->scheduleTaskRepository->expects($this->once())->method('search')->willReturn($result);

        $this->scheduleTaskRepository->expects($this->exactly(1))->method('update')->willReturnCallback(static function (array $data, Context $context): EntityWrittenContainerEvent {
            static::assertCount(1, $data);

            static::assertIsArray($data[0]);

            static::assertSame('cleanupTask', $data[0]['id']);
            static::assertSame(CleanupCartTask::getDefaultInterval(), $data[0]['defaultRunInterval']);
            static::assertArrayNotHasKey('runInterval', $data[0]);

            return new EntityWrittenContainerEvent($context, new NestedEventCollection(), []);
        });

        $this->scheduleTaskRepository->expects($this->never())->method('delete');
        $this->scheduleTaskRepository->expects($this->never())->method('create');

        $registry->registerTasks();
    }

    public function testRunIntervalIsUpdatedIfItMatchesDefault(): void
    {
        $tasks = [new CleanupCartTask()];

        $registry = new TaskRegistry($tasks, $this->scheduleTaskRepository, new ParameterBag([]), new NativeClock(), new AttributeScheduledTaskRegistry([], new Container(), new ParameterBag()));

        $taskEntity = new ScheduledTaskEntity();
        $taskEntity->setId('cleanupTask');
        $taskEntity->setName(CleanupCartTask::getTaskName());
        $taskEntity->setRunInterval(10);
        $taskEntity->setDefaultRunInterval(10);
        $taskEntity->setStatus(ScheduledTaskDefinition::STATUS_SCHEDULED);
        $taskEntity->setNextExecutionTime(new \DateTimeImmutable());
        $taskEntity->setScheduledTaskClass(CleanupCartTask::class);

        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturn(new ScheduledTaskCollection([$taskEntity]));

        $this->scheduleTaskRepository->expects($this->once())->method('search')->willReturn($result);

        $this->scheduleTaskRepository->expects($this->exactly(1))->method('update')->willReturnCallback(static function (array $data, Context $context): EntityWrittenContainerEvent {
            static::assertCount(1, $data);

            static::assertIsArray($data[0]);

            static::assertSame('cleanupTask', $data[0]['id']);
            static::assertSame(CleanupCartTask::getDefaultInterval(), $data[0]['defaultRunInterval']);
            static::assertSame(CleanupCartTask::getDefaultInterval(), $data[0]['runInterval']);

            return new EntityWrittenContainerEvent($context, new NestedEventCollection(), []);
        });

        $this->scheduleTaskRepository->expects($this->never())->method('delete');
        $this->scheduleTaskRepository->expects($this->never())->method('create');

        $registry->registerTasks();
    }

    public function testListAllTasks(): void
    {
        $this->scheduleTaskRepository->expects($this->never())->method('search');

        $taskEntity = new ScheduledTaskEntity();
        $taskEntity->setId('cleanupTask');
        $taskEntity->setName('foo');

        $repository = new StaticEntityRepository([new ScheduledTaskCollection([$taskEntity])]);

        $tasks = (new TaskRegistry([], $repository, new ParameterBag([]), new NativeClock(), new AttributeScheduledTaskRegistry([], new Container(), new ParameterBag())))->getAllTasks(Context::createDefaultContext());

        static::assertCount(1, $tasks);
        static::assertSame($taskEntity, $tasks->first());
    }

    public function testScheduleTaskSuccessfully(): void
    {
        $taskEntity = new ScheduledTaskEntity();
        $taskEntity->setId('test-task-id');
        $taskEntity->setName('test.task');
        $taskEntity->setStatus(ScheduledTaskDefinition::STATUS_SCHEDULED);

        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturnOnConsecutiveCalls(
            new ScheduledTaskCollection([$taskEntity]),
            new ScheduledTaskCollection([$taskEntity])
        );
        $result->method('first')->willReturn($taskEntity);

        $this->scheduleTaskRepository->expects($this->exactly(2))
            ->method('search')
            ->willReturn($result);

        $this->scheduleTaskRepository->expects($this->once())
            ->method('update')
            ->with(
                [[
                    'id' => 'test-task-id',
                    'status' => ScheduledTaskDefinition::STATUS_SCHEDULED,
                ]],
                static::isInstanceOf(Context::class)
            );

        $registry = new TaskRegistry([], $this->scheduleTaskRepository, new ParameterBag([]), new NativeClock(), new AttributeScheduledTaskRegistry([], new Container(), new ParameterBag()));
        $status = $registry->scheduleTask('test.task', false, false, Context::createDefaultContext());

        static::assertSame(ScheduledTaskDefinition::STATUS_SCHEDULED, $status);
    }

    public function testScheduleTaskWithImmediatelyOption(): void
    {
        $taskEntity = new ScheduledTaskEntity();
        $taskEntity->setId('test-task-id');
        $taskEntity->setName('test.task');
        $taskEntity->setStatus(ScheduledTaskDefinition::STATUS_SCHEDULED);

        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturnOnConsecutiveCalls(
            new ScheduledTaskCollection([$taskEntity]),
            new ScheduledTaskCollection([$taskEntity])
        );
        $result->method('first')->willReturn($taskEntity);

        $this->scheduleTaskRepository->expects($this->exactly(2))
            ->method('search')
            ->willReturn($result);

        $this->scheduleTaskRepository->expects($this->once())
            ->method('update')
            ->with(
                static::callback(static function (array $data): bool {
                    static::assertCount(1, $data);
                    static::assertSame('test-task-id', $data[0]['id']);
                    static::assertSame(ScheduledTaskDefinition::STATUS_SCHEDULED, $data[0]['status']);
                    static::assertInstanceOf(\DateTimeImmutable::class, $data[0]['nextExecutionTime']);

                    return true;
                }),
                static::isInstanceOf(Context::class)
            );

        $registry = new TaskRegistry([], $this->scheduleTaskRepository, new ParameterBag([]), new NativeClock(), new AttributeScheduledTaskRegistry([], new Container(), new ParameterBag()));
        $status = $registry->scheduleTask('test.task', true, false, Context::createDefaultContext());

        static::assertSame(ScheduledTaskDefinition::STATUS_SCHEDULED, $status);
    }

    public function testScheduleTaskFailsWhenRunningWithoutForce(): void
    {
        $taskEntity = new ScheduledTaskEntity();
        $taskEntity->setId('test-task-id');
        $taskEntity->setName('test.task');
        $taskEntity->setStatus(ScheduledTaskDefinition::STATUS_RUNNING);

        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturn(new ScheduledTaskCollection([$taskEntity]));
        $result->method('first')->willReturn($taskEntity);

        $this->scheduleTaskRepository->expects($this->once())
            ->method('search')
            ->willReturn($result);

        $this->scheduleTaskRepository->expects($this->never())
            ->method('update');

        $registry = new TaskRegistry([], $this->scheduleTaskRepository, new ParameterBag([]), new NativeClock(), new AttributeScheduledTaskRegistry([], new Container(), new ParameterBag()));
        $status = $registry->scheduleTask('test.task', false, false, Context::createDefaultContext());

        static::assertSame(ScheduledTaskDefinition::STATUS_RUNNING, $status);
    }

    public function testScheduleTaskFailsWhenQueuedWithoutForce(): void
    {
        $taskEntity = new ScheduledTaskEntity();
        $taskEntity->setId('test-task-id');
        $taskEntity->setName('test.task');
        $taskEntity->setStatus(ScheduledTaskDefinition::STATUS_QUEUED);

        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturn(new ScheduledTaskCollection([$taskEntity]));
        $result->method('first')->willReturn($taskEntity);

        $this->scheduleTaskRepository->expects($this->once())
            ->method('search')
            ->willReturn($result);

        $this->scheduleTaskRepository->expects($this->never())
            ->method('update');

        $registry = new TaskRegistry([], $this->scheduleTaskRepository, new ParameterBag([]), new NativeClock(), new AttributeScheduledTaskRegistry([], new Container(), new ParameterBag()));
        $status = $registry->scheduleTask('test.task', false, false, Context::createDefaultContext());

        static::assertSame(ScheduledTaskDefinition::STATUS_QUEUED, $status);
    }

    public function testScheduleTaskSucceedsWhenRunningWithForce(): void
    {
        $taskEntity = new ScheduledTaskEntity();
        $taskEntity->setId('test-task-id');
        $taskEntity->setName('test.task');
        $taskEntity->setStatus(ScheduledTaskDefinition::STATUS_RUNNING);

        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturnOnConsecutiveCalls(
            new ScheduledTaskCollection([$taskEntity]),
            new ScheduledTaskCollection([$taskEntity])
        );
        $result->method('first')->willReturn($taskEntity);

        $this->scheduleTaskRepository->expects($this->exactly(2))
            ->method('search')
            ->willReturn($result);

        $this->scheduleTaskRepository->expects($this->once())
            ->method('update')
            ->with(
                [[
                    'id' => 'test-task-id',
                    'status' => ScheduledTaskDefinition::STATUS_SCHEDULED,
                ]],
                static::isInstanceOf(Context::class)
            );

        $registry = new TaskRegistry([], $this->scheduleTaskRepository, new ParameterBag([]), new NativeClock(), new AttributeScheduledTaskRegistry([], new Container(), new ParameterBag()));
        $status = $registry->scheduleTask('test.task', false, true, Context::createDefaultContext());

        static::assertSame(ScheduledTaskDefinition::STATUS_RUNNING, $status);
    }

    public function testScheduleTaskThrowsExceptionWhenTaskNotFound(): void
    {
        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturn(new ScheduledTaskCollection([]));
        $result->method('first')->willReturn(null);

        $this->scheduleTaskRepository->expects($this->once())
            ->method('search')
            ->willReturn($result);

        $registry = new TaskRegistry([], $this->scheduleTaskRepository, new ParameterBag([]), new NativeClock(), new AttributeScheduledTaskRegistry([], new Container(), new ParameterBag()));

        $this->expectExceptionObject(new \RuntimeException('Tried to fetch "non.existing.task" scheduled task, but scheduled task does not exist'));

        $registry->scheduleTask('non.existing.task', false, false, Context::createDefaultContext());
    }

    public function testDeactivateTaskSuccessfully(): void
    {
        $taskEntity = new ScheduledTaskEntity();
        $taskEntity->setId('test-task-id');
        $taskEntity->setName('test.task');
        $taskEntity->setStatus(ScheduledTaskDefinition::STATUS_INACTIVE);

        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturnOnConsecutiveCalls(
            new ScheduledTaskCollection([$taskEntity]),
            new ScheduledTaskCollection([$taskEntity])
        );
        $result->method('first')->willReturn($taskEntity);

        $this->scheduleTaskRepository->expects($this->exactly(2))
            ->method('search')
            ->willReturn($result);

        $this->scheduleTaskRepository->expects($this->once())
            ->method('update')
            ->with(
                [[
                    'id' => 'test-task-id',
                    'status' => ScheduledTaskDefinition::STATUS_INACTIVE,
                ]],
                static::isInstanceOf(Context::class)
            );

        $registry = new TaskRegistry([], $this->scheduleTaskRepository, new ParameterBag([]), new NativeClock(), new AttributeScheduledTaskRegistry([], new Container(), new ParameterBag()));
        $status = $registry->deactivateTask('test.task', false, Context::createDefaultContext());

        static::assertSame(ScheduledTaskDefinition::STATUS_INACTIVE, $status);
    }

    public function testDeactivateTaskFailsWhenRunningWithoutForce(): void
    {
        $taskEntity = new ScheduledTaskEntity();
        $taskEntity->setId('test-task-id');
        $taskEntity->setName('test.task');
        $taskEntity->setStatus(ScheduledTaskDefinition::STATUS_RUNNING);

        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturn(new ScheduledTaskCollection([$taskEntity]));
        $result->method('first')->willReturn($taskEntity);

        $this->scheduleTaskRepository->expects($this->once())
            ->method('search')
            ->willReturn($result);

        $this->scheduleTaskRepository->expects($this->never())
            ->method('update');

        $registry = new TaskRegistry([], $this->scheduleTaskRepository, new ParameterBag([]), new NativeClock(), new AttributeScheduledTaskRegistry([], new Container(), new ParameterBag()));
        $status = $registry->deactivateTask('test.task', false, Context::createDefaultContext());

        static::assertSame(ScheduledTaskDefinition::STATUS_RUNNING, $status);
    }

    public function testDeactivateTaskFailsWhenQueuedWithoutForce(): void
    {
        $taskEntity = new ScheduledTaskEntity();
        $taskEntity->setId('test-task-id');
        $taskEntity->setName('test.task');
        $taskEntity->setStatus(ScheduledTaskDefinition::STATUS_QUEUED);

        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturn(new ScheduledTaskCollection([$taskEntity]));
        $result->method('first')->willReturn($taskEntity);

        $this->scheduleTaskRepository->expects($this->once())
            ->method('search')
            ->willReturn($result);

        $this->scheduleTaskRepository->expects($this->never())
            ->method('update');

        $registry = new TaskRegistry([], $this->scheduleTaskRepository, new ParameterBag([]), new NativeClock(), new AttributeScheduledTaskRegistry([], new Container(), new ParameterBag()));
        $status = $registry->deactivateTask('test.task', false, Context::createDefaultContext());

        static::assertSame(ScheduledTaskDefinition::STATUS_QUEUED, $status);
    }

    public function testDeactivateTaskSucceedsWhenRunningWithForce(): void
    {
        $taskEntity = new ScheduledTaskEntity();
        $taskEntity->setId('test-task-id');
        $taskEntity->setName('test.task');
        $taskEntity->setStatus(ScheduledTaskDefinition::STATUS_RUNNING);

        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturnOnConsecutiveCalls(
            new ScheduledTaskCollection([$taskEntity]),
            new ScheduledTaskCollection([$taskEntity])
        );
        $result->method('first')->willReturn($taskEntity);

        $this->scheduleTaskRepository->expects($this->exactly(2))
            ->method('search')
            ->willReturn($result);

        $this->scheduleTaskRepository->expects($this->once())
            ->method('update')
            ->with(
                [[
                    'id' => 'test-task-id',
                    'status' => ScheduledTaskDefinition::STATUS_INACTIVE,
                ]],
                static::isInstanceOf(Context::class)
            );

        $registry = new TaskRegistry([], $this->scheduleTaskRepository, new ParameterBag([]), new NativeClock(), new AttributeScheduledTaskRegistry([], new Container(), new ParameterBag()));
        $status = $registry->deactivateTask('test.task', true, Context::createDefaultContext());

        static::assertSame(ScheduledTaskDefinition::STATUS_RUNNING, $status);
    }

    public function testDeactivateTaskThrowsExceptionWhenTaskNotFound(): void
    {
        $result = static::createStub(EntitySearchResult::class);
        $result->method('getEntities')->willReturn(new ScheduledTaskCollection([]));
        $result->method('first')->willReturn(null);

        $this->scheduleTaskRepository->expects($this->once())
            ->method('search')
            ->willReturn($result);

        $registry = new TaskRegistry([], $this->scheduleTaskRepository, new ParameterBag([]), new NativeClock(), new AttributeScheduledTaskRegistry([], new Container(), new ParameterBag()));

        $this->expectExceptionObject(new \RuntimeException('Tried to fetch "non.existing.task" scheduled task, but scheduled task does not exist'));

        $registry->deactivateTask('non.existing.task', false, Context::createDefaultContext());
    }

    public function testAttributeTasksAreCreated(): void
    {
        $this->scheduleTaskRepository->expects($this->never())->method('search');

        $repository = new StaticEntityRepository([new ScheduledTaskCollection()]);

        $registry = new TaskRegistry([], $repository, new ParameterBag(), new NativeClock(), AttributeTasks::createRegistry(conditionalEnabled: false));
        $registry->registerTasks();

        static::assertSame(
            [
                [[
                    'name' => 'test.invokable',
                    'scheduledTaskClass' => InvokableTask::class,
                    'runInterval' => 86400,
                    'defaultRunInterval' => 86400,
                    'status' => ScheduledTaskDefinition::STATUS_SCHEDULED,
                ]],
                [[
                    'name' => 'test.conditional',
                    'scheduledTaskClass' => ConditionalTask::class,
                    'runInterval' => 3600,
                    'defaultRunInterval' => 3600,
                    'status' => ScheduledTaskDefinition::STATUS_SKIPPED,
                ]],
            ],
            $repository->creates
        );
    }

    public function testRegisteredAttributeTasksAreKeptAndFollowAChangedDefaultInterval(): void
    {
        $this->scheduleTaskRepository->expects($this->never())->method('search');

        $invokable = new ScheduledTaskEntity();
        $invokable->setId('invokable');
        $invokable->setName('test.invokable');
        $invokable->setRunInterval(60);
        $invokable->setDefaultRunInterval(60);
        $invokable->setStatus(ScheduledTaskDefinition::STATUS_SCHEDULED);
        $invokable->setNextExecutionTime(new \DateTimeImmutable());
        $invokable->setScheduledTaskClass(InvokableTask::class);

        $conditional = new ScheduledTaskEntity();
        $conditional->setId('conditional');
        $conditional->setName('test.conditional');
        $conditional->setRunInterval(3600);
        $conditional->setDefaultRunInterval(3600);
        $conditional->setStatus(ScheduledTaskDefinition::STATUS_SCHEDULED);
        $conditional->setNextExecutionTime(new \DateTimeImmutable());
        $conditional->setScheduledTaskClass(ConditionalTask::class);

        $repository = new StaticEntityRepository([new ScheduledTaskCollection([$invokable, $conditional])]);

        $registry = new TaskRegistry([], $repository, new ParameterBag(), new NativeClock(), AttributeTasks::createRegistry());
        $registry->registerTasks();

        static::assertSame([], $repository->deletes, 'Attribute tasks are still available and must not be removed');
        static::assertSame(
            [[['defaultRunInterval' => 86400, 'runInterval' => 86400, 'id' => 'invokable']]],
            $repository->updates
        );
    }
}
