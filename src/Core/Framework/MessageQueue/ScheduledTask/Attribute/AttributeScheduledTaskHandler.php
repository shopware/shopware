<?php declare(strict_types=1);

namespace Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskEntity;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskExecutor;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Runs the tasks registered with {@see AsScheduledTask}.
 *
 * @internal
 */
#[Package('framework')]
#[AsMessageHandler]
final readonly class AttributeScheduledTaskHandler
{
    public function __construct(
        private AttributeScheduledTaskRegistry $registry,
        private ScheduledTaskExecutor $executor,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(AttributeScheduledTask $message): void
    {
        $taskClass = $message->taskClass;

        if (!$this->registry->has($taskClass)) {
            $this->logger->warning(\sprintf(
                'Scheduled task "%s" is not registered, this might be due to version mismatch during deployments when the task was queued by a version that the worker is not running yet.',
                $taskClass
            ));

            return;
        }

        $this->executor->executeCallable(
            $message->taskId,
            $this->registry->getTaskName($taskClass),
            $this->registry->shouldRescheduleOnFailure($taskClass),
            fn () => $this->registry->run($taskClass),
            fn (ScheduledTaskEntity $taskEntity) => $this->registry->getNextExecutionTime($taskClass, $taskEntity),
        );
    }
}
