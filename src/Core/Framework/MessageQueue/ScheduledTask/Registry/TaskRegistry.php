<?php declare(strict_types=1);

namespace Shopware\Core\Framework\MessageQueue\ScheduledTask\Registry;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\MessageQueueException;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\AttributeScheduledTaskRegistry;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskDefinition;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskEntity;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

#[Package('framework')]
class TaskRegistry
{
    /**
     * @internal
     *
     * @param iterable<int, ScheduledTask> $tasks
     * @param EntityRepository<ScheduledTaskCollection> $scheduledTaskRepository
     */
    public function __construct(
        private readonly iterable $tasks,
        private readonly EntityRepository $scheduledTaskRepository,
        private readonly ParameterBagInterface $parameterBag,
        private readonly ClockInterface $clock,
        private readonly AttributeScheduledTaskRegistry $attributeTasks,
    ) {
    }

    public function getAllTasks(Context $context): ScheduledTaskCollection
    {
        $criteria = new Criteria();
        $criteria->addSorting(new FieldSorting('createdAt'));

        return $this->scheduledTaskRepository
            ->search($criteria, $context)
            ->getEntities();
    }

    public function registerTasks(): void
    {
        $context = Context::createDefaultContext();

        $alreadyRegisteredTasks = $this->scheduledTaskRepository
            ->search(new Criteria(), $context)
            ->getEntities();

        $this->upsertTasks($alreadyRegisteredTasks, $context);

        $deletionPayload = $this->getDeletionPayload($alreadyRegisteredTasks);

        if ($deletionPayload !== []) {
            $this->scheduledTaskRepository->delete($deletionPayload, $context);
        }
    }

    public function scheduleTask(string $name, bool $immediately, bool $force, Context $context): string
    {
        $scheduledTask = $this->fetchScheduledTask($name, $context);

        if (!$force && \in_array($scheduledTask->getStatus(), [ScheduledTaskDefinition::STATUS_QUEUED, ScheduledTaskDefinition::STATUS_RUNNING], true)) {
            return $scheduledTask->getStatus();
        }

        $data = [
            'id' => $scheduledTask->getId(),
            'status' => ScheduledTaskDefinition::STATUS_SCHEDULED,
        ];

        if ($immediately) {
            $data['nextExecutionTime'] = $this->clock->now();
        }

        $this->scheduledTaskRepository->update([$data], $context);

        return $this->fetchScheduledTask($name, $context)->getStatus();
    }

    public function deactivateTask(string $name, bool $force, Context $context): string
    {
        $scheduledTask = $this->fetchScheduledTask($name, $context);

        if (!$force && \in_array($scheduledTask->getStatus(), [ScheduledTaskDefinition::STATUS_QUEUED, ScheduledTaskDefinition::STATUS_RUNNING], true)) {
            return $scheduledTask->getStatus();
        }

        $this->scheduledTaskRepository->update([[
            'id' => $scheduledTask->getId(),
            'status' => ScheduledTaskDefinition::STATUS_INACTIVE,
        ]], $context);

        return $this->fetchScheduledTask($name, $context)->getStatus();
    }

    private function upsertTasks(ScheduledTaskCollection $alreadyRegisteredTasks, Context $context): void
    {
        $updates = [];
        foreach ($this->getAvailableTasks() as $taskClass => $task) {
            $registeredTask = $this->getAlreadyRegisteredTask($alreadyRegisteredTasks, $taskClass);
            if ($registeredTask !== null) {
                $updates[] = $this->getUpdatePayload($registeredTask, $task);

                continue;
            }

            $this->insertTask($taskClass, $task, $context);
        }

        $updates = array_values(array_filter($updates));
        if ($updates !== []) {
            $this->scheduledTaskRepository->update($updates, $context);
        }
    }

    /**
     * The tasks of both registration styles: {@see ScheduledTask} classes and `#[AsScheduledTask]` services.
     *
     * @return array<string, array{name: string, interval: int, shouldRun: bool}> indexed by the task class
     */
    private function getAvailableTasks(): array
    {
        $tasks = [];

        foreach ($this->tasks as $task) {
            if (!$task instanceof ScheduledTask) {
                throw MessageQueueException::missingExtends($task::class);
            }

            $tasks[$task::class] = [
                'name' => $task->getTaskName(),
                'interval' => $task->getDefaultInterval(),
                'shouldRun' => $task->shouldRun($this->parameterBag),
            ];
        }

        foreach ($this->attributeTasks->getTaskClasses() as $taskClass) {
            $tasks[$taskClass] = [
                'name' => $this->attributeTasks->getTaskName($taskClass),
                'interval' => $this->attributeTasks->getDefaultInterval($taskClass),
                'shouldRun' => $this->attributeTasks->shouldRun($taskClass),
            ];
        }

        return $tasks;
    }

    /**
     * @return list<array{id: string}>
     */
    private function getDeletionPayload(ScheduledTaskCollection $alreadyRegisteredTasks): array
    {
        $deletionPayload = [];
        $availableTasks = $this->getAvailableTasks();

        foreach ($alreadyRegisteredTasks as $registeredTask) {
            if (isset($availableTasks[$registeredTask->getScheduledTaskClass()])) {
                continue;
            }

            $deletionPayload[] = [
                'id' => $registeredTask->getId(),
            ];
        }

        return $deletionPayload;
    }

    private function getAlreadyRegisteredTask(
        ScheduledTaskCollection $alreadyScheduledTasks,
        string $taskClass
    ): ?ScheduledTaskEntity {
        return $alreadyScheduledTasks
                ->filter(static fn (ScheduledTaskEntity $registeredTask): bool => $registeredTask->getScheduledTaskClass() === $taskClass)
                ->first();
    }

    private function calculateNextExecutionTime(ScheduledTaskEntity $taskEntity): \DateTimeImmutable
    {
        $now = $this->clock->now();

        $nextExecutionTimeString = $taskEntity->getNextExecutionTime()->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $nextExecutionTime = new \DateTimeImmutable($nextExecutionTimeString);
        $newNextExecutionTime = $nextExecutionTime->modify(\sprintf('+%d seconds', $taskEntity->getRunInterval()));

        if ($newNextExecutionTime < $now) {
            return $now;
        }

        return $newNextExecutionTime;
    }

    /**
     * @param array{name: string, interval: int, shouldRun: bool} $task
     */
    private function insertTask(string $taskClass, array $task, Context $context): void
    {
        try {
            $this->scheduledTaskRepository->create([
                [
                    'name' => $task['name'],
                    'scheduledTaskClass' => $taskClass,
                    'runInterval' => $task['interval'],
                    'defaultRunInterval' => $task['interval'],
                    'status' => $task['shouldRun'] ? ScheduledTaskDefinition::STATUS_SCHEDULED : ScheduledTaskDefinition::STATUS_SKIPPED,
                ],
            ], $context);
        } catch (UniqueConstraintViolationException) {
            // this can happen if the function runs multiple times simultaneously
            // we just care that the task is registered afterward so we can safely ignore the error
        }
    }

    /**
     * @param array{name: string, interval: int, shouldRun: bool} $task
     *
     * @return array<string, mixed>
     */
    private function getUpdatePayload(ScheduledTaskEntity $registeredTask, array $task): array
    {
        $payload = [];
        if (!$task['shouldRun'] && \in_array($registeredTask->getStatus(), [ScheduledTaskDefinition::STATUS_QUEUED, ScheduledTaskDefinition::STATUS_SCHEDULED], true)) {
            $payload['status'] = ScheduledTaskDefinition::STATUS_SKIPPED;
        }

        if ($task['shouldRun'] && \in_array($registeredTask->getStatus(), [ScheduledTaskDefinition::STATUS_QUEUED, ScheduledTaskDefinition::STATUS_SKIPPED], true)) {
            $payload['status'] = ScheduledTaskDefinition::STATUS_SCHEDULED;
            $payload['nextExecutionTime'] = $this->calculateNextExecutionTime($registeredTask);
        }

        if ($task['interval'] !== $registeredTask->getDefaultRunInterval()) {
            // default run interval changed
            $payload['defaultRunInterval'] = $task['interval'];

            // if the run interval is still the default, update it to the new default
            if ($registeredTask->getRunInterval() === $registeredTask->getDefaultRunInterval()) {
                $payload['runInterval'] = $task['interval'];
            }
        }

        if ($payload !== []) {
            $payload['id'] = $registeredTask->getId();
        }

        return $payload;
    }

    private function fetchScheduledTask(string $name, Context $context): ScheduledTaskEntity
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('name', $name));
        $criteria->setLimit(1);

        $scheduledTask = $this->scheduledTaskRepository
            ->search($criteria, $context)
            ->getEntities()
            ->first();

        if (!$scheduledTask instanceof ScheduledTaskEntity) {
            throw MessageQueueException::notFound($name);
        }

        return $scheduledTask;
    }
}
