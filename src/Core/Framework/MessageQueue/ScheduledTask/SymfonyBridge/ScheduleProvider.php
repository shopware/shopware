<?php declare(strict_types=1);

namespace Shopware\Core\Framework\MessageQueue\ScheduledTask\SymfonyBridge;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\AttributeScheduledTaskRegistry;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskDefinition;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * @experimental stableVersion:v6.8.0 feature:SYMFONY_SCHEDULER
 */
#[Package('framework')]
class ScheduleProvider implements ScheduleProviderInterface
{
    /**
     * @internal
     *
     * @param iterable<int, ScheduledTask> $tasks
     */
    public function __construct(
        private readonly iterable $tasks,
        private readonly Connection $connection,
        private readonly CacheInterface $cache,
        private readonly LockFactory $lockFactory,
        private readonly AttributeScheduledTaskRegistry $attributeTasks,
    ) {
    }

    public function getSchedule(): Schedule
    {
        /** @var array<string, array{run_interval: int, status: string}> $dbConfigs */
        $dbConfigs = $this->connection->fetchAllAssociativeIndexed(
            'SELECT name, run_interval, status FROM scheduled_task'
        );

        $tasks = [];

        foreach ($this->tasks as $task) {
            $tasks[] = [$task::getTaskName(), $task::getDefaultInterval(), $task];
        }

        foreach ($this->attributeTasks->getTaskClasses() as $taskClass) {
            $tasks[] = [
                $this->attributeTasks->getTaskName($taskClass),
                $this->attributeTasks->getDefaultInterval($taskClass),
                $this->attributeTasks->createMessage($taskClass),
            ];
        }

        $schedules = [];

        foreach ($tasks as [$name, $defaultInterval, $task]) {
            if (\array_key_exists($name, $dbConfigs) && $dbConfigs[$name]['status'] === ScheduledTaskDefinition::STATUS_INACTIVE) {
                continue;
            }

            $interval = $dbConfigs[$name]['run_interval'] ?? $defaultInterval;
            $schedules[] = RecurringMessage::every($interval, $task);
        }

        $lock = $this->lockFactory->createLock('scheduled-task-shopware');

        return (new Schedule())
            ->with(...$schedules)
            ->stateful($this->cache)
            ->lock($lock);
    }
}
