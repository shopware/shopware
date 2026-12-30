<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\MessageQueue\ScheduledTask\Attribute\_fixtures;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\AsScheduledTask;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute\DynamicallyScheduledTask;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskEntity;

/**
 * @internal
 */
#[AsScheduledTask(name: 'test.dynamic', interval: AsScheduledTask::HOURLY)]
class DynamicTask implements DynamicallyScheduledTask
{
    public function __construct(private readonly ?\DateTimeInterface $nextExecutionTime)
    {
    }

    public function __invoke(): void
    {
    }

    public function getNextExecutionTime(ScheduledTaskEntity $taskEntity): ?\DateTimeInterface
    {
        return $this->nextExecutionTime;
    }
}
