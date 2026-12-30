<?php declare(strict_types=1);

namespace Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\DynamicallyScheduledTaskHandler;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskEntity;

/**
 * Implemented by {@see AsScheduledTask} services that compute their own next execution time from domain data
 * (e.g. the timestamp of the next pending record) instead of the default `now + runInterval` schedule.
 *
 * The counterpart of {@see DynamicallyScheduledTaskHandler} for tasks without a handler class.
 */
#[Package('framework')]
interface DynamicallyScheduledTask
{
    /**
     * Called after every run that gets rescheduled.
     * Return the time the task should next run at, or null to fall back to the default `now + runInterval` schedule.
     */
    public function getNextExecutionTime(ScheduledTaskEntity $taskEntity): ?\DateTimeInterface;
}
