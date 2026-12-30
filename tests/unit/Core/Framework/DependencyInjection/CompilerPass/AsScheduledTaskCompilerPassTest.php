<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DependencyInjection\CompilerPass;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DependencyInjection\CompilerPass\AsScheduledTaskCompilerPass;
use Shopware\Core\Framework\DependencyInjection\DependencyInjectionException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\AsScheduledTask;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\AttributeScheduledTaskRegistry;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;
use Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute\_fixtures\ConditionalTask;
use Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute\_fixtures\InvokableTask;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AsScheduledTaskCompilerPass::class)]
class AsScheduledTaskCompilerPassTest extends TestCase
{
    private ContainerBuilder $container;

    protected function setUp(): void
    {
        $this->container = new ContainerBuilder();
        $this->container->register('parameter_bag', ParameterBag::class);
        $this->container->register(AttributeScheduledTaskRegistry::class, AttributeScheduledTaskRegistry::class)
            ->setArguments([[], null, $this->container->getDefinition('parameter_bag')])
            ->setPublic(true);
    }

    public function testHandsTheTaggedTasksToTheRegistry(): void
    {
        $this->registerTask(InvokableTask::class);
        $this->registerTask(ConditionalTask::class);

        $this->container->compile();

        $registry = $this->container->get(AttributeScheduledTaskRegistry::class);
        static::assertInstanceOf(AttributeScheduledTaskRegistry::class, $registry);

        static::assertSame([InvokableTask::class, ConditionalTask::class], $registry->getTaskClasses());
        static::assertSame('test.invokable', $registry->getTaskName(InvokableTask::class));
        static::assertSame(86400, $registry->getDefaultInterval(InvokableTask::class));
        static::assertFalse($registry->shouldRescheduleOnFailure(InvokableTask::class));
        static::assertSame('test.conditional', $registry->getTaskName(ConditionalTask::class));
        static::assertSame(3600, $registry->getDefaultInterval(ConditionalTask::class));
        static::assertTrue($registry->shouldRescheduleOnFailure(ConditionalTask::class));

        $registry->run(ConditionalTask::class);
    }

    public function testRegistersTasksByClassWhenTheServiceIdDiffers(): void
    {
        $this->registerTask(InvokableTask::class, serviceId: 'my_plugin.task');

        $this->container->compile();

        $registry = $this->container->get(AttributeScheduledTaskRegistry::class);
        static::assertInstanceOf(AttributeScheduledTaskRegistry::class, $registry);
        static::assertSame([InvokableTask::class], $registry->getTaskClasses());

        $registry->run(InvokableTask::class);
    }

    public function testDoesNothingWhenTheRegistryIsNotRegistered(): void
    {
        $container = new ContainerBuilder();
        $container->register(InvokableTask::class, InvokableTask::class)->addTag(AsScheduledTaskCompilerPass::TAG);

        (new AsScheduledTaskCompilerPass())->process($container);

        static::assertFalse($container->hasDefinition(AttributeScheduledTaskRegistry::class));
    }

    public function testTaggedServiceWithoutAttributeThrows(): void
    {
        $this->registerTask(\stdClass::class);

        $this->expectExceptionObject(DependencyInjectionException::scheduledTaskAttributeMissing(\stdClass::class, AsScheduledTaskCompilerPass::TAG));

        (new AsScheduledTaskCompilerPass())->process($this->container);
    }

    public function testAttributeOnScheduledTaskMessageThrows(): void
    {
        $this->registerTask(AttributeOnTaskMessage::class);

        $this->expectExceptionObject(DependencyInjectionException::scheduledTaskAttributeOnTaskMessage(AttributeOnTaskMessage::class));

        (new AsScheduledTaskCompilerPass())->process($this->container);
    }

    public function testMissingMethodThrows(): void
    {
        $this->registerTask(TaskWithoutMethod::class);

        $this->expectExceptionObject(DependencyInjectionException::scheduledTaskMethodNotCallable(TaskWithoutMethod::class, '__invoke'));

        (new AsScheduledTaskCompilerPass())->process($this->container);
    }

    public function testMethodWithRequiredParametersThrows(): void
    {
        $this->registerTask(TaskWithRequiredParameter::class);

        $this->expectExceptionObject(DependencyInjectionException::scheduledTaskMethodNotCallable(TaskWithRequiredParameter::class, 'run'));

        (new AsScheduledTaskCompilerPass())->process($this->container);
    }

    public function testDuplicateTaskNameThrows(): void
    {
        $this->registerTask(InvokableTask::class);
        $this->registerTask(TaskWithDuplicateName::class);

        $this->expectExceptionObject(DependencyInjectionException::duplicateScheduledTaskName('test.invokable', InvokableTask::class, TaskWithDuplicateName::class));

        (new AsScheduledTaskCompilerPass())->process($this->container);
    }

    public function testNameOfAScheduledTaskClassCanNotBeReused(): void
    {
        $this->container->register(TaskClassWithInvokableName::class, TaskClassWithInvokableName::class)->addTag('shopware.scheduled.task');
        $this->registerTask(InvokableTask::class);

        $this->expectExceptionObject(DependencyInjectionException::duplicateScheduledTaskName('test.invokable', TaskClassWithInvokableName::class, InvokableTask::class));

        (new AsScheduledTaskCompilerPass())->process($this->container);
    }

    /**
     * @param class-string $class
     */
    private function registerTask(string $class, ?string $serviceId = null): void
    {
        $this->container->register($serviceId ?? $class, $class)->addTag(AsScheduledTaskCompilerPass::TAG);
        $this->container->addCompilerPass(new AsScheduledTaskCompilerPass());
    }
}

/**
 * @internal
 */
#[AsScheduledTask(name: 'test.on_message', interval: 60)]
class AttributeOnTaskMessage extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'test.on_message';
    }

    public static function getDefaultInterval(): int
    {
        return 60;
    }
}

/**
 * @internal
 */
#[AsScheduledTask(name: 'test.without_method', interval: 60)]
class TaskWithoutMethod
{
}

/**
 * @internal
 */
#[AsScheduledTask(name: 'test.required_parameter', interval: 60, method: 'run')]
class TaskWithRequiredParameter
{
    public function run(string $required): void
    {
    }
}

/**
 * @internal
 */
#[AsScheduledTask(name: 'test.invokable', interval: 60)]
class TaskWithDuplicateName
{
    public function __invoke(): void
    {
    }
}

/**
 * @internal
 */
class TaskClassWithInvokableName extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'test.invokable';
    }

    public static function getDefaultInterval(): int
    {
        return 60;
    }
}
