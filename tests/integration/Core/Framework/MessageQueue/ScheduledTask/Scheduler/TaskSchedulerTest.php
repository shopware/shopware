<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\MessageQueue\ScheduledTask\Scheduler;

use Doctrine\DBAL\Connection;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\AttributeScheduledTaskRegistry;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskDefinition;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskEntity;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Scheduler\TaskScheduler;
use Shopware\Core\Framework\Test\MessageQueue\fixtures\FooMessage;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Tests\Integration\Core\Framework\MessageQueue\fixtures\TestTask;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @internal
 */
#[Package('framework')]
class TaskSchedulerTest extends TestCase
{
    use IntegrationTestBehaviour;

    /**
     * @var EntityRepository<ScheduledTaskCollection>
     */
    private EntityRepository $scheduledTaskRepo;

    private MockObject&MessageBusInterface $messageBus;

    private TaskScheduler $scheduler;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->scheduledTaskRepo = static::getContainer()->get('scheduled_task.repository');
        $this->messageBus = $this->createMock(MessageBusInterface::class);

        $this->scheduler = new TaskScheduler(
            $this->scheduledTaskRepo,
            $this->messageBus,
            new ParameterBag(),
            new Logger('test'),
            12,
            new NativeClock(),
            new AttributeScheduledTaskRegistry([], new Container(), new ParameterBag()),
        );

        $this->connection = static::getContainer()->get(Connection::class);
    }

    public function testScheduleTasks(): void
    {
        $this->connection->executeStatement('DELETE FROM scheduled_task');

        $taskId = Uuid::randomHex();
        $this->scheduledTaskRepo->create([
            [
                'id' => $taskId,
                'name' => 'test',
                'scheduledTaskClass' => TestTask::class,
                'runInterval' => 300,
                'defaultRunInterval' => 300,
                'status' => ScheduledTaskDefinition::STATUS_SCHEDULED,
                'nextExecutionTime' => (new \DateTime())->modify('-1 second'),
            ],
        ], Context::createDefaultContext());

        $this->messageBus->expects($this->once())
            ->method('dispatch')
            ->with(static::callback(static function (TestTask $task) use ($taskId): bool {
                static::assertSame($taskId, $task->getTaskId());

                return true;
            }))
            ->willReturn(new Envelope(new TestTask()));

        $this->scheduler->queueScheduledTasks();

        $task = $this->scheduledTaskRepo->search(new Criteria([$taskId]), Context::createDefaultContext())->getEntities()->get($taskId);
        static::assertInstanceOf(ScheduledTaskEntity::class, $task);
        static::assertSame(ScheduledTaskDefinition::STATUS_QUEUED, $task->getStatus());
    }

    public function testScheduleTasksGetsRequeuedAfterItIsStuck(): void
    {
        $this->connection->executeStatement('DELETE FROM scheduled_task');

        $taskId = Uuid::randomHex();
        $this->scheduledTaskRepo->create([
            [
                'id' => $taskId,
                'name' => 'test',
                'scheduledTaskClass' => TestTask::class,
                'runInterval' => 300,
                'defaultRunInterval' => 300,
                'status' => ScheduledTaskDefinition::STATUS_RUNNING,
                'nextExecutionTime' => (new \DateTime()),
            ],
        ], Context::createDefaultContext());

        // Fake that the task was updated 12 hours ago, so it is stuck
        $this->connection->executeStatement('
            UPDATE scheduled_task
            SET updated_at = :time
            WHERE id = :id
        ', [
            'id' => Uuid::fromHexToBytes($taskId),
            'time' => (new \DateTime())->modify('-12 hours')->modify('-1 seconds')->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        $this->messageBus->expects($this->once())
            ->method('dispatch')
            ->with(static::callback(static function (TestTask $task) use ($taskId): bool {
                static::assertSame($taskId, $task->getTaskId());

                return true;
            }))
            ->willReturn(new Envelope(new TestTask()));

        $this->scheduler->queueScheduledTasks();

        $task = $this->scheduledTaskRepo->search(new Criteria([$taskId]), Context::createDefaultContext())->getEntities()->get($taskId);
        static::assertInstanceOf(ScheduledTaskEntity::class, $task);
        static::assertSame(ScheduledTaskDefinition::STATUS_QUEUED, $task->getStatus());
    }

    public function testScheduleTasksDoesntScheduleFutureTask(): void
    {
        $this->connection->executeStatement('DELETE FROM scheduled_task');

        $taskId = Uuid::randomHex();
        $this->scheduledTaskRepo->create([
            [
                'id' => $taskId,
                'name' => 'test',
                'scheduledTaskClass' => TestTask::class,
                'runInterval' => 300,
                'defaultRunInterval' => 300,
                'status' => ScheduledTaskDefinition::STATUS_SCHEDULED,
                'nextExecutionTime' => (new \DateTime())->modify('+1 minute'),
            ],
        ], Context::createDefaultContext());

        $this->messageBus->expects($this->never())
            ->method('dispatch');

        $this->scheduler->queueScheduledTasks();

        $task = $this->scheduledTaskRepo->search(new Criteria([$taskId]), Context::createDefaultContext())->getEntities()->get($taskId);
        static::assertInstanceOf(ScheduledTaskEntity::class, $task);
        static::assertSame(ScheduledTaskDefinition::STATUS_SCHEDULED, $task->getStatus());
    }

    #[DataProvider('nonScheduledStatus')]
    public function testScheduleTasksDoesntScheduleNotScheduledTask(string $status): void
    {
        $this->connection->executeStatement('DELETE FROM scheduled_task');

        $taskId = Uuid::randomHex();
        $this->scheduledTaskRepo->create([
            [
                'id' => $taskId,
                'name' => 'test',
                'scheduledTaskClass' => TestTask::class,
                'runInterval' => 300,
                'defaultRunInterval' => 300,
                'status' => $status,
                'nextExecutionTime' => (new \DateTime())->modify('-1 second'),
            ],
        ], Context::createDefaultContext());

        $this->messageBus->expects($this->never())
            ->method('dispatch');

        $this->scheduler->queueScheduledTasks();

        $task = $this->scheduledTaskRepo->search(new Criteria([$taskId]), Context::createDefaultContext())->getEntities()->get($taskId);
        static::assertInstanceOf(ScheduledTaskEntity::class, $task);
        static::assertSame($status, $task->getStatus());
    }

    /**
     * @return list<array{0: string}>
     */
    public static function nonScheduledStatus(): array
    {
        return [
            [ScheduledTaskDefinition::STATUS_RUNNING],
            [ScheduledTaskDefinition::STATUS_FAILED],
            [ScheduledTaskDefinition::STATUS_QUEUED],
            [ScheduledTaskDefinition::STATUS_INACTIVE],
        ];
    }

    public function testScheduleTasksThrowsExceptionWhenTryingToScheduleWrongClass(): void
    {
        $this->expectExceptionObject(new \RuntimeException(\sprintf(
            'Tried to schedule "%s", but class does not extend ScheduledTask',
            FooMessage::class
        )));
        $this->connection->executeStatement('DELETE FROM scheduled_task');

        $context = Context::createDefaultContext();

        // tasks will be scheduled in sort sequence of their ids
        $taskId1 = '2206c460e1054f2290d86fb4379cc021';
        $taskId2 = 'cc65a904c6d246479e6c4958f262a17f';

        $this->scheduledTaskRepo->create([
            [
                'id' => $taskId1,
                'name' => 'test_1',
                'scheduledTaskClass' => FooMessage::class,
                'runInterval' => 300,
                'defaultRunInterval' => 300,
                'status' => ScheduledTaskDefinition::STATUS_SCHEDULED,
                'nextExecutionTime' => (new \DateTime())->modify('-1 second'),
            ],
        ], $context);

        $this->scheduledTaskRepo->create([
            [
                'id' => $taskId2,
                'name' => 'test_2',
                'scheduledTaskClass' => TestTask::class,
                'runInterval' => 300,
                'defaultRunInterval' => 300,
                'status' => ScheduledTaskDefinition::STATUS_SCHEDULED,
                'nextExecutionTime' => (new \DateTime())->modify('-1 minute'),
            ],
        ], $context);

        $this->messageBus->expects($this->never())
            ->method('dispatch');

        try {
            $this->scheduler->queueScheduledTasks();
        } catch (\Exception $exception) {
            $task2Entity = $this->scheduledTaskRepo->search(new Criteria([$taskId2]), $context)->getEntities()->get($taskId2);
            static::assertInstanceOf(ScheduledTaskEntity::class, $task2Entity);
            static::assertSame(ScheduledTaskDefinition::STATUS_SCHEDULED, $task2Entity->getStatus());

            throw $exception;
        }
    }

    /**
     * @deprecated tag:v6.8.0 - will be removed
     */
    public function testGetNextExecutionTime(): void
    {
        Feature::skipTestIfActive('v6.8.0.0', $this);

        $this->connection->executeStatement('DELETE FROM scheduled_task');

        $nextExecutionTime = new \DateTime();
        $this->scheduledTaskRepo->create([
            [
                'name' => 'test',
                'scheduledTaskClass' => TestTask::class,
                'runInterval' => 300,
                'defaultRunInterval' => 300,
                'status' => ScheduledTaskDefinition::STATUS_SCHEDULED,
                'nextExecutionTime' => $nextExecutionTime,
            ],
            [
                'name' => 'test',
                'scheduledTaskClass' => FooMessage::class,
                'runInterval' => 300,
                'defaultRunInterval' => 300,
                'status' => ScheduledTaskDefinition::STATUS_FAILED,
                'nextExecutionTime' => $nextExecutionTime->modify('-10 seconds'),
            ],
        ], Context::createDefaultContext());

        $this->messageBus->expects($this->never())
            ->method('dispatch');

        $result = $this->scheduler->getNextExecutionTime();
        static::assertInstanceOf(\DateTime::class, $result);
        // when saving the Date to the DB the microseconds aren't saved, so we can't simply compare the datetime objects
        static::assertSame(
            $nextExecutionTime->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            $result->format(Defaults::STORAGE_DATE_TIME_FORMAT)
        );
    }

    /**
     * @deprecated tag:v6.8.0 - will be removed
     */
    public function testGetNextExecutionTimeIgnoresNotScheduledTasks(): void
    {
        Feature::skipTestIfActive('v6.8.0.0', $this);

        $this->connection->executeStatement('DELETE FROM scheduled_task');

        $nextExecutionTime = new \DateTime();
        $this->scheduledTaskRepo->create([
            [
                'name' => 'test',
                'scheduledTaskClass' => TestTask::class,
                'runInterval' => 300,
                'defaultRunInterval' => 300,
                'status' => ScheduledTaskDefinition::STATUS_FAILED,
                'nextExecutionTime' => $nextExecutionTime->modify('-10 seconds'),
            ],
        ], Context::createDefaultContext());

        $this->messageBus->expects($this->never())
            ->method('dispatch');

        static::assertNull($this->scheduler->getNextExecutionTime());
    }

    public function testGetMinRunInterval(): void
    {
        $this->connection->executeStatement('DELETE FROM scheduled_task');

        $this->scheduledTaskRepo->create([
            [
                'name' => 'test',
                'scheduledTaskClass' => TestTask::class,
                'runInterval' => 200,
                'defaultRunInterval' => 200,
                'status' => ScheduledTaskDefinition::STATUS_SCHEDULED,
                'nextExecutionTime' => new \DateTime(),
            ],
            [
                'name' => 'test',
                'scheduledTaskClass' => FooMessage::class,
                'runInterval' => 5,
                'defaultRunInterval' => 5,
                'status' => ScheduledTaskDefinition::STATUS_FAILED,
                'nextExecutionTime' => new \DateTime(),
            ],
        ], Context::createDefaultContext());

        $this->messageBus->expects($this->never())
            ->method('dispatch');

        static::assertSame(5, $this->scheduler->getMinRunInterval());
    }

    public function testGetMinRunIntervalWhenEmpty(): void
    {
        $this->connection->executeStatement('DELETE FROM scheduled_task');

        $this->messageBus->expects($this->never())
            ->method('dispatch');

        static::assertNull($this->scheduler->getMinRunInterval());
    }
}
