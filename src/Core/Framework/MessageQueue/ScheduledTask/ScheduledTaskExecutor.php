<?php declare(strict_types=1);

namespace Shopware\Core\Framework\MessageQueue\ScheduledTask;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;

#[Package('framework')]
final class ScheduledTaskExecutor
{
    /**
     * @internal
     *
     * @param EntityRepository<ScheduledTaskCollection> $scheduledTaskRepository
     */
    public function __construct(
        private readonly EntityRepository $scheduledTaskRepository,
        private readonly LoggerInterface $exceptionLogger,
        private readonly ClockInterface $clock,
    ) {
    }

    public function execute(ScheduledTaskHandler $handler, ScheduledTask $task): void
    {
        $this->doExecute(
            $task->getTaskId(),
            $task->getTaskName(),
            $task->shouldRescheduleOnFailure(),
            $handler->run(...),
            fn (string $taskId, ScheduledTaskEntity $taskEntity) => $this->reschedule($handler, $task, $taskId, $taskEntity),
        );
    }

    /**
     * @internal runs a task that has no {@see ScheduledTask} and {@see ScheduledTaskHandler} class,
     * see {@see Attribute\AsScheduledTask}
     *
     * @param \Closure(): void $run
     * @param (\Closure(ScheduledTaskEntity): ?\DateTimeInterface)|null $nextExecutionTime returns the time the task
     *                                                                                     should next run at, or null to fall back to the default `now + runInterval` schedule
     */
    public function executeCallable(?string $taskId, string $taskName, bool $rescheduleOnFailure, \Closure $run, ?\Closure $nextExecutionTime = null): void
    {
        $this->doExecute(
            $taskId,
            $taskName,
            $rescheduleOnFailure,
            $run,
            fn (string $taskId, ScheduledTaskEntity $taskEntity) => $this->persistNextExecutionTime($taskId, $taskEntity, $nextExecutionTime?->__invoke($taskEntity)),
        );
    }

    /**
     * @param \Closure(): void $run
     * @param \Closure(string, ScheduledTaskEntity): void $reschedule
     */
    private function doExecute(?string $taskId, string $taskName, bool $rescheduleOnFailure, \Closure $run, \Closure $reschedule): void
    {
        if ($taskId === null) {
            // run task independent of the schedule
            $run();

            return;
        }

        $taskEntity = $this->scheduledTaskRepository
            ->search(new Criteria([$taskId]), Context::createCLIContext())
            ->getEntities()
            ->get($taskId);

        if ($taskEntity === null || !$taskEntity->isExecutionAllowed()) {
            return;
        }

        $this->markTaskRunning($taskId);

        try {
            $run();
        } catch (\Throwable $e) {
            if ($rescheduleOnFailure) {
                $this->exceptionLogger->error(
                    'Scheduled task failed with: ' . $e->getMessage(),
                    [
                        'error' => $e,
                        'scheduledTask' => $taskName,
                    ]
                );

                $reschedule($taskId, $taskEntity);

                return;
            }

            $this->markTaskFailed($taskId);

            throw $e;
        }

        $reschedule($taskId, $taskEntity);
    }

    private function markTaskRunning(string $taskId): void
    {
        $this->scheduledTaskRepository->update([
            [
                'id' => $taskId,
                'status' => ScheduledTaskDefinition::STATUS_RUNNING,
            ],
        ], Context::createCLIContext());
    }

    private function markTaskFailed(string $taskId): void
    {
        $this->scheduledTaskRepository->update([
            [
                'id' => $taskId,
                'status' => ScheduledTaskDefinition::STATUS_FAILED,
            ],
        ], Context::createCLIContext());
    }

    private function reschedule(ScheduledTaskHandler $handler, ScheduledTask $task, string $taskId, ScheduledTaskEntity $taskEntity): void
    {
        if ($handler instanceof DynamicallyScheduledTaskHandler) {
            $this->persistNextExecutionTime($taskId, $taskEntity, $handler->getNextExecutionTime($task, $taskEntity));

            return;
        }

        if (!Feature::isActive('v6.8.0.0')) {
            // BC: a subclass may still override the deprecated rescheduleTask() hook, which persists itself
            Feature::silent('v6.8.0.0', fn () => $handler->rescheduleNext($task, $taskEntity));

            return;
        }

        $this->persistNextExecutionTime($taskId, $taskEntity, null);
    }

    private function persistNextExecutionTime(string $taskId, ScheduledTaskEntity $taskEntity, ?\DateTimeInterface $nextExecutionTime): void
    {
        $now = $this->clock->now();

        if ($nextExecutionTime === null) {
            $nextExecutionTimeString = $taskEntity->getNextExecutionTime()->format(Defaults::STORAGE_DATE_TIME_FORMAT);
            $nextExecutionTime = (new \DateTimeImmutable($nextExecutionTimeString))->modify(\sprintf('+%d seconds', $taskEntity->getRunInterval()));
        }

        if ($nextExecutionTime < $now) {
            $nextExecutionTime = $now;
        }

        $this->scheduledTaskRepository->update([
            [
                'id' => $taskId,
                'status' => ScheduledTaskDefinition::STATUS_SCHEDULED,
                'lastExecutionTime' => $now,
                'nextExecutionTime' => $nextExecutionTime,
            ],
        ], Context::createCLIContext());
    }
}
