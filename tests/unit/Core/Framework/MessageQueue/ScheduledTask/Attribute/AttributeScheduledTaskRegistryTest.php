<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\MessageQueueException;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\AttributeScheduledTask;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\AttributeScheduledTaskRegistry;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskEntity;
use Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute\_fixtures\AttributeTasks;
use Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute\_fixtures\ConditionalTask;
use Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute\_fixtures\DynamicTask;
use Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute\_fixtures\InvokableTask;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AttributeScheduledTaskRegistry::class)]
class AttributeScheduledTaskRegistryTest extends TestCase
{
    public function testExposesTheAttributeConfiguration(): void
    {
        $registry = AttributeTasks::createRegistry();

        static::assertSame([InvokableTask::class, ConditionalTask::class], $registry->getTaskClasses());
        static::assertTrue($registry->has(ConditionalTask::class));
        static::assertFalse($registry->has(\stdClass::class));
        static::assertSame('test.conditional', $registry->getTaskName(ConditionalTask::class));
        static::assertSame(3600, $registry->getDefaultInterval(ConditionalTask::class));
        static::assertTrue($registry->shouldRescheduleOnFailure(ConditionalTask::class));
        static::assertFalse($registry->shouldRescheduleOnFailure(InvokableTask::class));
    }

    public function testTaskWithoutConditionAlwaysRuns(): void
    {
        $registry = AttributeTasks::createRegistry(conditionalEnabled: false);

        static::assertTrue($registry->shouldRun(InvokableTask::class));
    }

    public function testConditionalTaskDecidesFromTheParameterBag(): void
    {
        static::assertTrue(AttributeTasks::createRegistry(conditionalEnabled: true)->shouldRun(ConditionalTask::class));
        static::assertFalse(AttributeTasks::createRegistry(conditionalEnabled: false)->shouldRun(ConditionalTask::class));
    }

    public function testCreatesTheMessageForATask(): void
    {
        $message = AttributeTasks::createRegistry()->createMessage(InvokableTask::class, 'task-id');

        static::assertEquals(new AttributeScheduledTask(InvokableTask::class, 'test.invokable', 'task-id'), $message);
    }

    public function testRunCallsInvokeByDefault(): void
    {
        $task = new InvokableTask();

        AttributeTasks::createRegistry(invokableTask: $task)->run(InvokableTask::class);

        static::assertSame(1, $task->runs);
    }

    public function testRunCallsTheConfiguredMethod(): void
    {
        $task = new ConditionalTask();

        AttributeTasks::createRegistry(conditionalTask: $task)->run(ConditionalTask::class);

        static::assertSame(1, $task->runs);
    }

    public function testTaskWithoutDynamicScheduleHasNoNextExecutionTime(): void
    {
        $registry = AttributeTasks::createRegistry();

        static::assertNull($registry->getNextExecutionTime(InvokableTask::class, new ScheduledTaskEntity()));
    }

    public function testDynamicallyScheduledTaskDecidesItsNextExecutionTime(): void
    {
        $nextExecutionTime = new \DateTimeImmutable('2026-06-08 18:30:00');

        $locator = new Container();
        $locator->set(DynamicTask::class, new DynamicTask($nextExecutionTime));

        $registry = new AttributeScheduledTaskRegistry(
            [DynamicTask::class => ['name' => 'test.dynamic', 'interval' => 3600, 'rescheduleOnFailure' => false, 'method' => '__invoke']],
            $locator,
            new ParameterBag(),
        );

        static::assertSame($nextExecutionTime, $registry->getNextExecutionTime(DynamicTask::class, new ScheduledTaskEntity()));
    }

    public function testUnknownTaskThrows(): void
    {
        $registry = AttributeTasks::createRegistry();

        $this->expectExceptionObject(MessageQueueException::unknownAttributeScheduledTask(\stdClass::class));

        $registry->getTaskName(\stdClass::class);
    }

    public function testRunThrowsWhenTheConfiguredMethodIsNotCallable(): void
    {
        $locator = new Container();
        $locator->set(InvokableTask::class, new InvokableTask());

        $registry = new AttributeScheduledTaskRegistry(
            [InvokableTask::class => ['name' => 'test.invokable', 'interval' => 60, 'rescheduleOnFailure' => false, 'method' => 'missing']],
            $locator,
            new ParameterBag(),
        );

        $this->expectExceptionObject(MessageQueueException::scheduledTaskMethodNotCallable(InvokableTask::class, 'missing'));

        $registry->run(InvokableTask::class);
    }
}
