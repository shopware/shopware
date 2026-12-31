<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\SymfonyBridge;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\AttributeScheduledTask;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\AttributeScheduledTaskRegistry;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskDefinition;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\SymfonyBridge\ScheduleProvider;
use Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute\_fixtures\AttributeTasks;
use Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute\_fixtures\ConditionalTask;
use Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute\_fixtures\InvokableTask;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Scheduler\Generator\MessageGenerator;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ScheduleProvider::class)]
class ScheduleProviderTest extends TestCase
{
    public function testScheduleIsBuildFromScheduledTasks(): void
    {
        $tasks = [
            new TestTask1(),
            new TestTask2(),
        ];

        $scheduleProvider = new ScheduleProvider(
            $tasks,
            static::createStub(Connection::class),
            new ArrayAdapter(),
            new LockFactory(new InMemoryStore()),
            new AttributeScheduledTaskRegistry([], new Container(), new ParameterBag()),
        );

        $mockClock = new MockClock();
        $generator = new MessageGenerator($scheduleProvider, 'foo', $mockClock);

        $initialmessages = iterator_to_array($generator->getMessages(), false);

        $mockClock->sleep(20);
        $messages = iterator_to_array($generator->getMessages(), false);

        static::assertCount(0, $initialmessages);
        static::assertCount(3, $messages);

        static::assertInstanceOf(ScheduledTask::class, $messages[0]);
        static::assertSame('test_task_1', $messages[0]->getTaskName());

        static::assertInstanceOf(ScheduledTask::class, $messages[1]);
        static::assertSame('test_task_1', $messages[1]->getTaskName());

        static::assertInstanceOf(ScheduledTask::class, $messages[2]);
        static::assertSame('test_task_2', $messages[2]->getTaskName());
    }

    public function testScheduleContainsAttributeTasks(): void
    {
        $scheduleProvider = new ScheduleProvider(
            [],
            static::createStub(Connection::class),
            new ArrayAdapter(),
            new LockFactory(new InMemoryStore()),
            AttributeTasks::createRegistry(),
        );

        $mockClock = new MockClock();
        $generator = new MessageGenerator($scheduleProvider, 'foo', $mockClock);
        iterator_to_array($generator->getMessages(), false);

        $mockClock->sleep(3600);

        static::assertEquals(
            [new AttributeScheduledTask(ConditionalTask::class, 'test.conditional')],
            iterator_to_array($generator->getMessages(), false),
            'Only the hourly task is due, and it runs independent of the scheduled_task entity'
        );

        $mockClock->sleep(86400 - 3600);

        static::assertContainsEquals(
            new AttributeScheduledTask(InvokableTask::class, 'test.invokable'),
            iterator_to_array($generator->getMessages(), false),
        );
    }

    public function testScheduleIsOverwrittenByDatabase(): void
    {
        $tasks = [
            new TestTask1(),
            new TestTask2(),
            new TestTask3(),
        ];

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociativeIndexed')->willReturn(
            [
                'test_task_1' => [
                    'run_interval' => 20,
                    'status' => ScheduledTaskDefinition::STATUS_SCHEDULED,
                ],
                'test_task_3' => [
                    'run_interval' => 20,
                    'status' => ScheduledTaskDefinition::STATUS_INACTIVE,
                ],
            ]
        );

        $scheduleProvider = new ScheduleProvider(
            $tasks,
            $connection,
            new ArrayAdapter(),
            new LockFactory(new InMemoryStore()),
            new AttributeScheduledTaskRegistry([], new Container(), new ParameterBag()),
        );

        $mockClock = new MockClock();
        $generator = new MessageGenerator($scheduleProvider, 'foo', $mockClock);

        $initialmessages = iterator_to_array($generator->getMessages(), false);

        $mockClock->sleep(20);
        $messages = iterator_to_array($generator->getMessages(), false);

        static::assertCount(0, $initialmessages);
        static::assertCount(2, $messages);

        static::assertInstanceOf(ScheduledTask::class, $messages[0]);
        static::assertSame('test_task_1', $messages[0]->getTaskName());

        static::assertInstanceOf(ScheduledTask::class, $messages[1]);
        static::assertSame('test_task_2', $messages[1]->getTaskName());
    }
}

/**
 * @internal
 */
class TestTask1 extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'test_task_1';
    }

    public static function getDefaultInterval(): int
    {
        return 10;
    }
}

/**
 * @internal
 */
class TestTask2 extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'test_task_2';
    }

    public static function getDefaultInterval(): int
    {
        return 20;
    }
}

/**
 * @internal
 */
class TestTask3 extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'test_task_3';
    }

    public static function getDefaultInterval(): int
    {
        return 30;
    }
}
