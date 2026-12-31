<?php declare(strict_types=1);

namespace Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute;

use Shopware\Core\Framework\Log\Package;

/**
 * Turns a service into a scheduled task, without a separate task and handler class.
 *
 * The service is called through its `__invoke()` method, or through the method named in `method`.
 * Implement {@see ConditionalScheduledTask} to skip the task depending on the container configuration.
 *
 * Services that are not autoconfigured have to be tagged with `shopware.as_scheduled_task`.
 *
 * @codeCoverageIgnore
 */
#[Package('framework')]
#[\Attribute(\Attribute::TARGET_CLASS)]
final class AsScheduledTask
{
    public const MINUTELY = 60;
    public const HOURLY = 3600;
    public const DAILY = 86400;
    public const WEEKLY = 604800;

    /**
     * @param string $name the unique technical name of the task, e.g. `log_entry.cleanup`
     * @param int $interval the default interval in seconds the task should run in
     * @param bool $rescheduleOnFailure whether a failed run is logged and rescheduled instead of marking the task as failed
     * @param string $method the public method without required parameters that runs the task
     */
    public function __construct(
        public string $name,
        public int $interval,
        public bool $rescheduleOnFailure = false,
        public string $method = '__invoke',
    ) {
    }
}
