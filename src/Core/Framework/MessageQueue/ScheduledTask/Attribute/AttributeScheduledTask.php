<?php declare(strict_types=1);

namespace Shopware\Core\Framework\MessageQueue\ScheduledTask\Attribute;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\AsyncMessageInterface;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskMessageInterface;

/**
 * The message that is dispatched for every task registered with {@see AsScheduledTask}.
 *
 * @internal
 *
 * @codeCoverageIgnore
 */
#[Package('framework')]
final readonly class AttributeScheduledTask implements ScheduledTaskMessageInterface, AsyncMessageInterface
{
    /**
     * @param string $taskClass the class of the service carrying the {@see AsScheduledTask} attribute
     * @param string|null $taskId the id of the `scheduled_task` entity, null runs the task independent of the schedule
     */
    public function __construct(
        public string $taskClass,
        public string $taskName,
        public ?string $taskId = null,
    ) {
    }
}
