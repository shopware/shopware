<?php declare(strict_types=1);

namespace Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute;

use Psr\Container\ContainerInterface;
use Shopware\Core\Framework\DependencyInjection\CompilerPass\AsScheduledTaskCompilerPass;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\MessageQueueException;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskEntity;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

/**
 * Knows every task registered with {@see AsScheduledTask}, filled by the {@see AsScheduledTaskCompilerPass}.
 *
 * @internal
 *
 * @phpstan-type TaskConfig array{name: string, interval: int, rescheduleOnFailure: bool, method: string}
 */
#[Package('framework')]
class AttributeScheduledTaskRegistry
{
    /**
     * @param array<string, TaskConfig> $tasks indexed by the class of the task service
     * @param ContainerInterface $locator the task services, indexed by their class
     */
    public function __construct(
        private readonly array $tasks,
        private readonly ContainerInterface $locator,
        private readonly ParameterBagInterface $parameterBag,
    ) {
    }

    public function has(string $taskClass): bool
    {
        return isset($this->tasks[$taskClass]);
    }

    /**
     * @return list<string>
     */
    public function getTaskClasses(): array
    {
        return array_keys($this->tasks);
    }

    public function getTaskName(string $taskClass): string
    {
        return $this->get($taskClass)['name'];
    }

    public function getDefaultInterval(string $taskClass): int
    {
        return $this->get($taskClass)['interval'];
    }

    public function shouldRescheduleOnFailure(string $taskClass): bool
    {
        return $this->get($taskClass)['rescheduleOnFailure'];
    }

    public function shouldRun(string $taskClass): bool
    {
        $this->get($taskClass);

        if (!is_a($taskClass, ConditionalScheduledTask::class, true)) {
            return true;
        }

        return $taskClass::shouldRun($this->parameterBag);
    }

    public function createMessage(string $taskClass, ?string $taskId = null): AttributeScheduledTask
    {
        return new AttributeScheduledTask($taskClass, $this->getTaskName($taskClass), $taskId);
    }

    public function run(string $taskClass): void
    {
        $method = $this->get($taskClass)['method'];
        $callable = [$this->locator->get($taskClass), $method];

        if (!\is_callable($callable)) {
            throw MessageQueueException::scheduledTaskMethodNotCallable($taskClass, $method);
        }

        $callable();
    }

    /**
     * @return \DateTimeInterface|null null when the task follows the default `now + runInterval` schedule
     */
    public function getNextExecutionTime(string $taskClass, ScheduledTaskEntity $taskEntity): ?\DateTimeInterface
    {
        $this->get($taskClass);

        $task = $this->locator->get($taskClass);

        if (!$task instanceof DynamicallyScheduledTask) {
            return null;
        }

        return $task->getNextExecutionTime($taskEntity);
    }

    /**
     * @return TaskConfig
     */
    private function get(string $taskClass): array
    {
        return $this->tasks[$taskClass] ?? throw MessageQueueException::unknownAttributeScheduledTask($taskClass);
    }
}
