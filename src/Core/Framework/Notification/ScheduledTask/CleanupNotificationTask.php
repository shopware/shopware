<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Notification\ScheduledTask;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

/**
 * @codeCoverageIgnore
 *
 * @internal
 */
#[Package('framework')]
class CleanupNotificationTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'notification.cleanup';
    }

    public static function getDefaultInterval(): int
    {
        return self::DAILY;
    }

    public static function shouldRescheduleOnFailure(): bool
    {
        return true;
    }
}
